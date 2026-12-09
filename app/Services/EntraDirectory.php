<?php

namespace App\Services;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Microsoft Entra ID users for the console's self-service owner form
 * (docs/self-service-remote.md): the people picker, the Windows-user
 * suggestion and adding an owner by UPN or mail. Read through Microsoft Graph
 * with the signed-in admin's own delegated token (User.Read.All, requested at
 * console SSO sign-in when CORTENDESK_DIRECTORY_SCOPE is set, kept encrypted
 * in their session). No app permission, no app-only token: /my never calls
 * Graph (the person's object ID comes from the Access token).
 *
 * A user is returned as
 *   ['oid', 'upn', 'mail', 'display_name', 'enabled' (bool), 'member' (bool)].
 * Not found is null. No token, or an expired one: EntraSignInRequired. Any
 * other failure: EntraUnavailable.
 */
class EntraDirectory
{
    public const GRAPH = 'https://graph.microsoft.com/v1.0';

    /** Session key of the encrypted delegated token: {token, expires}. */
    public const SESSION_TOKEN = 'cortendesk.directory_token';

    private const SELECT = 'id,displayName,userPrincipalName,mail,accountEnabled,userType';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** The scope to add at console SSO sign-in, or '' (picker off). */
    public static function scope(): string
    {
        return trim((string) config('cortendesk.self_service.directory_scope', ''));
    }

    /** Keep the sign-in access token (Graph audience) for the picker. Never logged. */
    public static function remember(Session $session, ?string $token, int|string|null $expiresIn): void
    {
        $token = (string) $token;
        if (self::scope() === '' || $token === '') {
            $session->forget(self::SESSION_TOKEN);

            return;
        }
        $session->put(self::SESSION_TOKEN, Crypt::encryptString(json_encode([
            'token' => $token,
            // A minute early, so a call never starts with a token about to lapse.
            'expires' => time() + max(0, (int) $expiresIn - 60),
        ])));
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_TOKEN);
    }

    private function token(): string
    {
        try {
            $data = json_decode(Crypt::decryptString((string) session(self::SESSION_TOKEN, '')), true);
        } catch (\Throwable) {
            $data = null;
        }
        if (! is_array($data) || ! is_string($data['token'] ?? null) || (int) ($data['expires'] ?? 0) <= time()) {
            throw new EntraSignInRequired('no_token');
        }

        return $data['token'];
    }

    public static function isOid(?string $value): bool
    {
        return is_string($value) && preg_match(self::UUID, strtolower($value)) === 1;
    }

    /** A user by object ID, or null. */
    public function user(string $oid): ?array
    {
        $oid = strtolower(trim($oid));
        if (! self::isOid($oid)) {
            return null;
        }

        return $this->one($this->get('/users/'.$oid, ['$select' => self::SELECT]));
    }

    /**
     * A user by UPN, mail or any SMTP alias (proxyAddresses), or by object ID.
     * Null when Entra has nobody by that name.
     */
    public function find(string $identifier): ?array
    {
        $identifier = mb_strtolower(trim($identifier));
        if (self::isOid($identifier)) {
            return $this->user($identifier);
        }
        if (strlen($identifier) > 254 || filter_var($identifier, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $quoted = self::quote($identifier);

        return $this->one($this->get('/users/'.rawurlencode($identifier), ['$select' => self::SELECT]))
            ?? $this->first($this->get('/users', ['$filter' => "mail eq $quoted", '$select' => self::SELECT, '$top' => '2']))
            ?? $this->first($this->get('/users', [
                '$filter' => 'proxyAddresses/any(p:p eq '.self::quote('smtp:'.$identifier).')',
                '$select' => self::SELECT, '$top' => '2', '$count' => 'true',
            ], advanced: true));
    }

    /**
     * People picker: enabled member users whose name, mail or UPN starts with
     * the words typed. At most $top.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $term, int $top = 8): array
    {
        // $search takes "property:words"; quotes and backslashes would end the phrase.
        $term = trim(preg_replace('/\s+/', ' ', str_replace(['"', '\\'], ' ', $term)));
        if (mb_strlen($term) < 3) {
            return [];
        }
        $term = mb_substr($term, 0, 64);
        $search = '"displayName:'.$term.'" OR "mail:'.$term.'" OR "userPrincipalName:'.$term.'"';

        $json = $this->get('/users', [
            '$search' => $search,
            '$filter' => "accountEnabled eq true and userType eq 'Member'",
            '$select' => self::SELECT,
            '$top' => (string) max(1, min(25, $top)),
            '$count' => 'true',
        ], advanced: true);

        $users = array_values(array_filter(
            array_map(fn ($u) => is_array($u) ? self::shape($u) : null, (array) ($json['value'] ?? [])),
            fn ($u) => $u !== null && $u['enabled'] && $u['member'],
        ));
        usort($users, fn ($a, $b) => strcasecmp((string) $a['display_name'], (string) $b['display_name']));

        return $users;
    }

    /** An enabled member user by on-premises sAMAccountName (the Windows user), or null. */
    public function bySamAccountName(string $sam): ?array
    {
        $sam = mb_strtolower(trim($sam));
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $sam)) {
            return null;
        }
        $user = $this->first($this->get('/users', [
            '$filter' => 'onPremisesSamAccountName eq '.self::quote($sam),
            '$select' => self::SELECT, '$top' => '2', '$count' => 'true',
        ], advanced: true));

        return $user && $user['enabled'] && $user['member'] ? $user : null;
    }

    /** OData string literal. */
    private static function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    /** @return array<string, mixed>|null */
    public static function shape(array $u): ?array
    {
        $oid = strtolower((string) ($u['id'] ?? ''));
        if (! self::isOid($oid)) {
            return null;
        }

        return [
            'oid' => $oid,
            'upn' => mb_strtolower((string) ($u['userPrincipalName'] ?? '')) ?: null,
            'mail' => mb_strtolower((string) ($u['mail'] ?? '')) ?: null,
            'display_name' => trim((string) ($u['displayName'] ?? '')) ?: null,
            'enabled' => ($u['accountEnabled'] ?? false) === true,
            'member' => strcasecmp((string) ($u['userType'] ?? 'Member'), 'Member') === 0,
        ];
    }

    private function one(?array $json): ?array
    {
        return $json === null ? null : self::shape($json);
    }

    /** The only match, or null when there is none (or, ambiguously, several). */
    private function first(?array $json): ?array
    {
        $value = (array) ($json['value'] ?? []);

        return count($value) === 1 && is_array($value[0]) ? self::shape($value[0]) : null;
    }

    /**
     * GET a Graph path. Null on 404 (and 400 for a lookup by UPN that is not
     * one); 401 means the admin's token is no longer good; throws on every
     * other failure.
     */
    private function get(string $path, array $query, bool $advanced = false): ?array
    {
        $url = self::GRAPH.$path.'?'.implode('&', array_map(
            fn ($k, $v) => $k.'='.rawurlencode((string) $v),
            array_keys($query), $query,
        ));

        $response = $this->send($url, $advanced);
        if ($response->status() === 401) {
            self::forget();
            throw new EntraSignInRequired('token_rejected');
        }
        if ($response->status() === 404 || ($response->status() === 400 && str_starts_with($path, '/users/'))) {
            return null;
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new EntraUnavailable('graph_http_'.$response->status());
        }

        return $response->json();
    }

    private function send(string $url, bool $advanced): Response
    {
        $token = $this->token();
        try {
            return Http::timeout(8)->connectTimeout(4)->acceptJson()->withoutRedirecting()
                ->withToken($token)
                ->withHeaders($advanced ? ['ConsistencyLevel' => 'eventual'] : [])
                ->get($url);
        } catch (\Throwable) {
            throw new EntraUnavailable('graph_unreachable');
        }
    }
}
