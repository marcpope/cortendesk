<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SelfServiceIdentity;
use App\Models\Device;
use App\Models\SelfServiceSession;
use App\Models\Setting;
use App\Services\SelfService;
use App\Services\ServerLink;
use App\Services\WebClientAddressBookPassword;
use App\Support\IceServers;
use App\Support\SelfServiceAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Self-service remote, "My PC" (docs/self-service-remote.md).
 *
 * Staff open /my behind Cloudflare Access. SelfServiceIdentity has already
 * verified their Access token and found their Entra object ID; this
 * controller only ever uses the email and object ID it put on the request.
 * They see the devices IT assigned to that object ID (and enabled), and connect with the web client unattended: the device's
 * escrowed address-book password signs in, so nobody has to accept.
 *
 * Each connect is an internal session like a share link's viewer: one per
 * device (another owner sees "In use by" until the first disconnects), at
 * most max_minutes long, and every ping re-checks the token, the owner, the
 * remote flag and the feature flag (the middleware and check() below). A session that fails any of them ends, and the device is
 * asked to close its connections (SelfService::end).
 *
 * Routes: GET /my, POST /my/start, /my/ping, /my/end, /my/password.
 */
class SelfServiceController extends Controller
{
    private const DEVICE_ID = '/^[A-Za-z0-9_-]{1,64}$/';

    /** The device list, or the web client for one device. */
    public function show(Request $request): Response
    {
        $email = $this->email($request);
        $oid = $this->oid($request);
        $devices = $this->devices($oid);

        $wanted = (string) $request->query('d', '');
        if ($wanted !== '') {
            $device = preg_match(self::DEVICE_ID, $wanted) ? $devices->firstWhere('rustdesk_id', $wanted) : null;
            if (! $device) {
                $this->deny($request, $email, $wanted, 'not_owner_page');

                return $this->message('Not available', 'This PC is not assigned to you, or remote access to it is off. Contact IT.', 'ri-forbid-line', 403);
            }

            if ($busy = SelfService::inUseBy($device, $oid)) {
                return $this->inUse($busy);
            }

            return $this->client($device, $devices->count() > 1);
        }

        if ($devices->isEmpty()) {
            SelfServiceAudit::log('self_service.denied', $request, $email, null, 'no_devices');

            return $this->message('No PC assigned', 'No PC is set up for remote access for '.$email.'. Contact IT.', 'ri-computer-line');
        }

        $inUse = $devices->mapWithKeys(fn (Device $d) => [$d->id => SelfService::inUseBy($d, $oid)])->filter();

        if ($devices->count() === 1 && ! $inUse->has($devices->first()->id)) {
            return $this->client($devices->first(), false);
        }

        return response()->view('self-service.list', ['email' => $email, 'devices' => $devices, 'inUse' => $inUse]);
    }

    /** Open a session for one device and hand out what the web client needs. */
    public function start(Request $request): JsonResponse
    {
        $email = $this->email($request);
        $oid = $this->oid($request);
        $wanted = (string) $request->input('device', '');
        $device = preg_match(self::DEVICE_ID, $wanted)
            ? Device::query()->where('rustdesk_id', $wanted)->first()
            : null;

        if ($reason = SelfService::refusal($device, $oid)) {
            $this->deny($request, $email, $wanted, $reason);

            return $this->refuse(403, 'not_allowed', 'This PC is not assigned to you, or remote access to it is off. Contact IT.');
        }
        if (! WebClientAddressBookPassword::escrowedEntryFor($device->rustdesk_id)) {
            $this->deny($request, $email, $wanted, 'no_escrowed_password');

            return $this->refuse(409, 'not_ready', 'This PC is not ready for remote access yet. Contact IT.');
        }

        $key = Str::random(48);
        $replaced = collect();
        $busy = null;
        $session = DB::transaction(function () use ($device, $email, $oid, $key, $request, &$replaced, &$busy) {
            // One session per device: someone else connected keeps it, and the
            // same person reconnecting replaces their own.
            Device::query()->whereKey($device->id)->lockForUpdate()->first();
            if ($busy = SelfService::inUseBy($device, $oid)) {
                return null;
            }
            // Not live: this person's own earlier session, or someone's page
            // that stopped pinging and the sweep has not ended yet.
            $replaced = SelfServiceSession::query()
                ->where('device_id', $device->id)->whereNull('ended_at')->get();

            return SelfServiceSession::create([
                'device_id' => $device->id,
                'email' => $email,
                'entra_oid' => $oid,
                'key_hash' => SelfServiceSession::hashKey($key),
                'ip' => Str::limit((string) $request->ip(), 64, ''),
                'country' => $this->country($request),
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'started_at' => now(),
                'last_seen_at' => now(),
                'expires_at' => now()->addMinutes(SelfService::maxMinutes()),
            ]);
        });
        if ($session === null) {
            $this->deny($request, $email, $wanted, 'in_use');

            return $this->refuse(409, 'in_use', 'This PC is in use by '.$busy.'. Try again when they disconnect.');
        }
        foreach ($replaced as $old) {
            SelfService::end($old, 'replaced', $request);
        }
        $session->setRelation('device', $device);
        SelfServiceAudit::log('self_service.connect', $request, $email, $device, null, $session);

        [$wsIdUrl, $wsRelayUrl] = SelfService::wsUrls();
        $myId = SelfService::myId($session);

        return $this->json([
            'session' => $key,
            'device_name' => $this->deviceName($device),
            'expires_at' => $session->expires_at->getTimestamp(),
            'ping_seconds' => SelfServiceSession::PING_SECONDS,
            'client' => [
                'peerId' => $device->rustdesk_id,
                'serverKeyB64' => Setting::server('public_key'),
                'wsIdUrl' => $wsIdUrl,
                'wsRelayUrl' => $wsRelayUrl,
                'myId' => $myId,
                // Shown on the device and in its connection log.
                'myName' => Str::limit($email, 60, ''),
                'signalToken' => ServerLink::selfServiceTicket($session, $myId),
                'webrtc' => IceServers::forShareViewer(),
            ],
        ]);
    }

    /** The page is still open: re-check everything, answer with a fresh ticket, or 410. */
    public function ping(Request $request): JsonResponse
    {
        $session = $this->session($request);
        if (! $session) {
            return $this->refuse(410, 'ended', 'This remote session has ended.');
        }
        if ($reason = $this->check($request, $session)) {
            SelfService::end($session, $reason, $request);

            return $this->refuse(410, 'ended', 'This remote session has ended.');
        }
        $session->forceFill(['last_seen_at' => now()])->save();

        return $this->json([
            'ok' => true,
            'signal_token' => ServerLink::selfServiceTicket($session, SelfService::myId($session)),
        ]);
    }

    /** The page was closed. */
    public function end(Request $request): JsonResponse
    {
        $session = $this->session($request);
        if ($session && hash_equals((string) $session->entra_oid, $this->oid($request))) {
            SelfService::end($session, 'closed', $request);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * h1 = SHA256(password || salt) of the device's escrowed password, for
     * the web client's sign-in (the #134 address-book path). Only for the
     * device of a live session of this person, re-checked like a ping.
     */
    public function password(Request $request): JsonResponse
    {
        $id = (string) $request->input('id', '');
        $salt = (string) $request->input('salt', '');
        if (! preg_match(self::DEVICE_ID, $id) || ! preg_match('/^[\x21-\x7E]{1,128}$/', $salt)) {
            return $this->refuse(422, 'invalid', 'Invalid request.');
        }

        $session = $this->session($request);
        if (! $session) {
            return $this->refuse(410, 'ended', 'This remote session has ended.');
        }
        if ($reason = $this->check($request, $session)) {
            SelfService::end($session, $reason, $request);

            return $this->refuse(410, 'ended', 'This remote session has ended.');
        }
        if (! hash_equals($session->device->rustdesk_id, $id)) {
            $this->deny($request, $session->email, $id, 'password_wrong_device');

            return $this->refuse(404, 'no_password', 'No password for this device.');
        }

        $entry = WebClientAddressBookPassword::escrowedEntryFor($id);
        $h1 = $entry ? WebClientAddressBookPassword::h1Hex($entry, $salt) : null;
        if ($h1 === null) {
            return $this->refuse(404, 'no_password', 'No password for this device.');
        }
        SelfServiceAudit::log('self_service.password', $request, $session->email, $session->device, null, $session);

        return $this->json(['hash' => $h1]);
    }

    /** Why this session must end now, or null. */
    private function check(Request $request, SelfServiceSession $session): ?string
    {
        if (! hash_equals((string) $session->entra_oid, $this->oid($request))) {
            return 'identity_changed';
        }
        if ($session->isExpired()) {
            return 'max_duration';
        }

        return SelfService::refusal(Device::query()->withTrashed()->find($session->device_id), (string) $session->entra_oid);
    }

    private function email(Request $request): string
    {
        $email = $request->attributes->get(SelfServiceIdentity::EMAIL);
        // The middleware always sets it; refuse rather than guess if it did not.
        abort_unless(is_string($email) && $email !== '', 403);

        return $email;
    }

    /** The person's Entra object ID: owners are matched by this alone. */
    private function oid(Request $request): string
    {
        $oid = $request->attributes->get(SelfServiceIdentity::OID);
        abort_unless(is_string($oid) && $oid !== '', 403);

        return $oid;
    }

    /** @return Collection<int, Device> */
    private function devices(string $oid): Collection
    {
        return Device::query()->selfServiceFor($oid)
            ->orderByRaw('COALESCE(alias, hostname, rustdesk_id)')
            ->get();
    }

    private function session(Request $request): ?SelfServiceSession
    {
        $key = (string) $request->input('session', '');
        if ($key === '' || strlen($key) > 128) {
            return null;
        }

        return SelfServiceSession::query()->with('device')
            ->where('key_hash', SelfServiceSession::hashKey($key))
            ->whereNull('ended_at')
            ->first();
    }

    private function client(Device $device, bool $hasList): Response
    {
        $messages = array_replace((array) trans('webclient', [], 'en'), (array) trans('webclient'));

        return response()->view('self-service.client', [
            'device' => $device,
            'deviceName' => $this->deviceName($device),
            'hasList' => $hasList,
            'messages' => $messages,
        ]);
    }

    private function inUse(string $email): Response
    {
        return $this->message('PC in use', 'This PC is in use by '.$email.'. Try again when they disconnect.', 'ri-user-line', 409);
    }

    private function message(string $title, string $message, string $icon, int $status = 200): Response
    {
        return response()->view('self-service.message', compact('title', 'message', 'icon'), $status);
    }

    private function deny(Request $request, string $email, string $deviceId, string $reason): void
    {
        $device = preg_match(self::DEVICE_ID, $deviceId) ? Device::query()->where('rustdesk_id', $deviceId)->first() : null;
        SelfServiceAudit::log('self_service.denied', $request, $email, $device, $reason);
    }

    private function deviceName(Device $device): string
    {
        return (string) ($device->alias ?: $device->hostname ?: $device->rustdesk_id);
    }

    private function country(Request $request): ?string
    {
        $country = strtoupper((string) $request->header('Cf-IPCountry', ''));

        return preg_match('/^[A-Z0-9]{2}$/', $country) ? $country : null;
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status);
    }

    private function refuse(int $status, string $reason, string $error): JsonResponse
    {
        return response()->json(['reason' => $reason, 'error' => $error], $status);
    }
}
