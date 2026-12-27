<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\SerializesUsers;
use App\Http\Controllers\Controller;
use App\Models\ClientToken;
use App\Models\LoginLog;
use App\Models\OidcAuthRequest;
use App\Services\DeviceEnrollment;
use App\Services\OidcException;
use App\Services\OidcService;
use App\Services\OidcUserResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SSO for the RustDesk client itself (PLAN D3, client half; spec §6–7).
 *
 * The stock client already speaks this — no client modification, no custom
 * build. It calls POST /api/oidc/auth, opens the returned URL in the system
 * browser, and polls GET /api/oidc/auth-query until a token comes back.
 *
 * Two contract details from docs/client-api.md that are easy to get wrong and
 * fatal when wrong:
 *
 *  - The Rust paths IGNORE the HTTP status and read only the body, so every
 *    outcome here is a 200 with a JSON body. Errors are signalled by an
 *    `error` string.
 *  - While the authorization is pending the body must be exactly
 *    `{"error": "No authed oidc is found"}`. That substring is what makes the
 *    client keep polling; any other string aborts the flow and is shown to
 *    the user.
 */
class ClientOidcController extends Controller
{
    use SerializesUsers;

    /** The client's "keep polling" sentinel — must match verbatim. */
    private const PENDING = 'No authed oidc is found';

    /** Session key of the sign-in waiting for its approval. */
    private const APPROVAL = 'oidc_client_approval';

    public function __construct(private readonly OidcService $oidc) {}

    /** POST /api/oidc/auth — spec §6. Start the flow, hand back a code + URL. */
    public function auth(Request $request): JsonResponse
    {
        if (! $this->oidc->isEnabled()) {
            return response()->json(['error' => 'Single sign-on is not enabled on this server.']);
        }

        $deviceInfo = (array) $request->input('deviceInfo', []);

        $pending = OidcAuthRequest::start([
            'id' => $request->input('id'),
            'uuid' => $request->input('uuid'),
            'os' => $deviceInfo['os'] ?? null,
            'name' => $deviceInfo['name'] ?? null,
            'type' => $deviceInfo['type'] ?? null,
        ], (string) $request->input('op') ?: null);

        try {
            $url = $this->oidc->buildAuthorizationUrl(
                route('login.oidc.client-callback'),
                $pending->state,
                $pending->nonce,
                $pending->verifier,
            );
        } catch (OidcException $e) {
            $pending->delete();
            Log::warning('OIDC: client sign-in could not start', ['error' => $e->getMessage()]);

            return response()->json(['error' => $e->getMessage()]);
        }

        // `url` must be absolute — the client parses it with url::Url.
        return response()->json(['code' => $pending->code, 'url' => $url]);
    }

    /** GET /api/oidc/auth-query — spec §7. Polled once a second for 180s. */
    public function authQuery(Request $request): JsonResponse
    {
        $pending = OidcAuthRequest::query()
            ->where('code', (string) $request->query('code', ''))
            ->first();

        // An unknown or expired code reads as "still pending" rather than a
        // hard error: a hard error would abort a client that is merely slow,
        // and it avoids confirming which codes exist.
        if (! $pending || $pending->isExpired()) {
            return $this->pending();
        }

        if (! $pending->belongsToDevice($request->query('id'), $request->query('uuid'))) {
            return $this->pending();
        }

        if ($pending->failure) {
            $message = $pending->failure;
            $pending->delete();

            return response()->json(['error' => $message]);
        }

        if (! $pending->isAuthorized()) {
            return $this->pending();
        }

        $user = $pending->user;

        if (! $user) {
            $pending->delete();

            return response()->json(['error' => 'That account is no longer available.']);
        }

        $token = $pending->access_token;

        // One-shot: the code cannot be redeemed twice.
        $pending->delete();

        // AuthBody. `type` must be access_token for the client to persist it,
        // and user.info must be present or Rust deserialization fails and the
        // client silently hangs until its timeout.
        return response()->json([
            'access_token' => $token,
            'type' => 'access_token',
            'tfa_type' => '',
            'secret' => '',
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * Complete the browser half: called by the IdP redirect, not by the app.
     *
     * Runs in the browser the client opened, so there is no console sign-in
     * involved — everything needed was persisted when the flow started. It ends
     * at the approval page; no token exists until that is answered.
     */
    public function browserCallback(Request $request, OidcUserResolver $resolver)
    {
        $pending = OidcAuthRequest::query()
            ->where('state', (string) $request->query('state', ''))
            ->first();

        if (! $pending || $pending->isExpired()) {
            return $this->expired();
        }

        if ($request->query('error')) {
            return $this->fail($pending, __('messages.idp_rejected'));
        }

        try {
            $result = $this->oidc->exchangeCode(
                (string) $request->query('code', ''),
                route('login.oidc.client-callback'),
                $pending->verifier,
                $pending->nonce,
            );
        } catch (OidcException $e) {
            Log::warning('OIDC: client callback failed', ['error' => $e->getMessage()]);

            return $this->fail($pending, $e->getMessage());
        }

        $outcome = $resolver->resolve($result['claims']);

        if ($outcome['status'] !== 'ok' || ! $outcome['user']) {
            $this->logAttempt($pending, null, false);

            return $this->fail($pending, $outcome['message']);
        }

        // The browser only proves who is signed in at the provider, not who
        // started this: anybody can start a flow and send its link around. The
        // person at the browser has to approve the client named on the page.
        $pending->forceFill(['user_id' => $outcome['user']->id])->save();
        $request->session()->put(self::APPROVAL, ['id' => $pending->id, 'token' => Str::random(40)]);

        return redirect()->route('login.oidc.client-approve');
    }

    /** The approval page: which device is asking, and for which account. */
    public function showApproval(Request $request)
    {
        $approval = (array) $request->session()->get(self::APPROVAL);
        $pending = $this->awaitingApproval($approval);

        if (! $pending) {
            return $this->expired();
        }

        return $this->page('auth.oidc-client-approve', [
            'pending' => $pending,
            'token' => $approval['token'],
        ]);
    }

    /** The answer: a token is issued here and nowhere else in this flow. */
    public function approve(Request $request)
    {
        // One answer per sign-in, whatever it is.
        $approval = (array) $request->session()->pull(self::APPROVAL);
        $pending = $this->awaitingApproval($approval);

        if (! $pending || ! hash_equals((string) $approval['token'], (string) $request->input('token'))) {
            return $this->expired();
        }

        $user = $pending->user;

        if ($request->input('decision') !== 'approve') {
            $this->logAttempt($pending, $user->username, false);

            return $this->fail($pending, __('messages.client_sign_in_denied'));
        }

        $token = ClientToken::issue($user, [
            'id' => $pending->device_id,
            'uuid' => $pending->device_uuid,
            'os' => $pending->device_os,
            'name' => $pending->device_name,
            'type' => $pending->client_type,
        ]);

        // Same as a password sign-in: register or approve the device (#95, #110).
        DeviceEnrollment::signedIn($user, [
            'id' => $pending->device_id,
            'uuid' => $pending->device_uuid,
            'os' => $pending->device_os,
            'name' => $pending->device_name,
        ]);

        $pending->forceFill([
            'access_token' => $token->token,
            'authorized_at' => now(),
        ])->save();

        $this->logAttempt($pending, $user->username, true);

        return $this->page('auth.oidc-client-result', [
            'ok' => true,
            'message' => __('messages.signed_in_as', ['name' => $user->displayName()]),
        ]);
    }

    /** The flow this browser signed in for, while it can still be answered. */
    private function awaitingApproval(array $approval): ?OidcAuthRequest
    {
        $pending = OidcAuthRequest::query()->with('user')->find($approval['id'] ?? 0);

        return $pending && ! $pending->isExpired() && ! $pending->isAuthorized()
            && ! $pending->failure && $pending->user?->is_active ? $pending : null;
    }

    private function expired()
    {
        return $this->page('auth.oidc-client-result', [
            'ok' => false,
            'message' => __('messages.oidc_request_expired'),
        ], 400);
    }

    /** Never framed: the approve button must not be clickable from another site. */
    private function page(string $view, array $data, int $status = 200)
    {
        return response()->view($view, $data, $status, [
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
        ]);
    }

    /** Record the failure for the poller, then show it in the browser. */
    private function fail(OidcAuthRequest $pending, string $message)
    {
        $pending->forceFill(['failure' => $message])->save();

        return $this->page('auth.oidc-client-result', [
            'ok' => false,
            'message' => $message,
        ], 403);
    }

    private function logAttempt(OidcAuthRequest $pending, ?string $username, bool $ok): void
    {
        LoginLog::create([
            'user_id' => $ok ? $pending->user_id : null,
            'username' => $username ?: 'sso',
            'client' => $pending->client_type ?: 'client',
            'device_id' => $pending->device_id,
            'device_os' => $pending->device_os,
            'ip' => request()->ip(),
            'successful' => $ok,
        ]);
    }

    private function pending(): JsonResponse
    {
        return response()->json(['error' => self::PENDING]);
    }
}
