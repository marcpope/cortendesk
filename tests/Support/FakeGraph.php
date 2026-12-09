<?php

namespace Tests\Support;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A small Microsoft Graph for tests (self-service owners by Entra object ID).
 * Answers the requests App\Services\EntraDirectory makes with the console
 * admin's delegated token (signIn() puts one in the session):
 * GET /users/{id|upn}, and GET /users
 * with the $filter forms it uses (mail, proxyAddresses, onPremisesSamAccountName)
 * or a $search over displayName / mail / userPrincipalName.
 *
 * Use respond() from an Http::fake callback; null means "not Graph".
 */
class FakeGraph
{
    public const TOKEN = 'fake-delegated-token';

    /** @var list<array<string, mixed>> raw Graph users */
    public static array $users = [];

    public static bool $down = false;

    /** Graph status to answer with instead (e.g. 403 when not consented); 0 = normal. */
    public static int $status = 0;

    /** @var list<string> every Graph URL asked, in order */
    public static array $requests = [];

    /** @param  list<array<string, mixed>>  $users */
    public static function reset(array $users = []): void
    {
        self::$users = $users;
        self::$down = false;
        self::$status = 0;
        self::$requests = [];
        config(['cortendesk.self_service.directory_scope' => 'https://graph.microsoft.com/User.Read.All']);
    }

    /** The console admin signed in with SSO: their delegated token is in the session. */
    public static function signIn(int $expiresIn = 3600): void
    {
        \App\Services\EntraDirectory::remember(session()->driver(), self::TOKEN, $expiresIn);
    }

    public static function user(string $oid, string $upn, ?string $mail, string $name, array $extra = []): array
    {
        return $extra + [
            'id' => $oid,
            'userPrincipalName' => $upn,
            'mail' => $mail,
            'displayName' => $name,
            'accountEnabled' => true,
            'userType' => 'Member',
            'onPremisesSamAccountName' => null,
            'proxyAddresses' => $mail ? ['SMTP:'.$mail] : [],
        ];
    }

    /** The object ID of the user with this mail or UPN. */
    public static function oid(string $email): string
    {
        foreach (self::$users as $u) {
            if (strcasecmp((string) $u['mail'], $email) === 0 || strcasecmp($u['userPrincipalName'], $email) === 0) {
                return $u['id'];
            }
        }
        throw new \RuntimeException('FakeGraph: no user '.$email);
    }

    public static function respond(Request $request)
    {
        $url = $request->url();
        if (! str_starts_with($url, 'https://graph.microsoft.com/v1.0/')) {
            return null;
        }
        self::$requests[] = $url;
        if (self::$down) {
            return Http::response('down', 503);
        }
        if (self::$status !== 0) {
            return Http::response(['error' => ['code' => 'Authorization_RequestDenied']], self::$status);
        }
        if (($request->header('Authorization')[0] ?? '') !== 'Bearer '.self::TOKEN) {
            return Http::response('', 401);
        }

        $parts = parse_url($url);
        $path = substr($parts['path'], strlen('/v1.0'));
        parse_str($parts['query'] ?? '', $query);
        $advanced = ($request->header('ConsistencyLevel')[0] ?? '') === 'eventual';

        if (preg_match('~^/users/([^/]+)$~', $path, $m)) {
            $key = rawurldecode($m[1]);
            foreach (self::$users as $u) {
                if (strcasecmp($u['id'], $key) === 0 || strcasecmp($u['userPrincipalName'], $key) === 0) {
                    return Http::response($u);
                }
            }

            return Http::response(['error' => ['code' => 'Request_ResourceNotFound']], 404);
        }
        if ($path !== '/users') {
            return Http::response('', 404);
        }

        $users = self::$users;
        $filter = (string) ($query['$filter'] ?? '');
        $search = (string) ($query['$search'] ?? '');
        if ($search !== '') {
            if (! $advanced) {
                return Http::response(['error' => ['code' => 'Request_UnsupportedQuery']], 400);
            }
            preg_match_all('/"(\w+):([^"]*)"/', $search, $mm, PREG_SET_ORDER);
            $users = array_filter($users, function ($u) use ($mm) {
                foreach ($mm as [, $prop, $term]) {
                    if (stripos((string) ($u[$prop] ?? ''), trim($term)) !== false) {
                        return true;
                    }
                }

                return false;
            });
            if (str_contains($filter, 'accountEnabled eq true')) {
                $users = array_filter($users, fn ($u) => $u['accountEnabled'] === true);
            }
            if (str_contains($filter, "userType eq 'Member'")) {
                $users = array_filter($users, fn ($u) => $u['userType'] === 'Member');
            }
        } elseif (preg_match("/^mail eq '(.*)'$/", $filter, $m)) {
            $v = str_replace("''", "'", $m[1]);
            $users = array_filter($users, fn ($u) => strcasecmp((string) $u['mail'], $v) === 0);
        } elseif (preg_match("/^proxyAddresses\\/any\\(p:p eq '(.*)'\\)$/", $filter, $m)) {
            if (! $advanced) {
                return Http::response(['error' => ['code' => 'Request_UnsupportedQuery']], 400);
            }
            $v = str_replace("''", "'", $m[1]);
            $users = array_filter($users, fn ($u) => in_array(strtolower($v), array_map('strtolower', $u['proxyAddresses']), true));
        } elseif (preg_match("/^onPremisesSamAccountName eq '(.*)'$/", $filter, $m)) {
            if (! $advanced) {
                return Http::response(['error' => ['code' => 'Request_UnsupportedQuery']], 400);
            }
            $v = str_replace("''", "'", $m[1]);
            $users = array_filter($users, fn ($u) => strcasecmp((string) $u['onPremisesSamAccountName'], $v) === 0);
        } else {
            return Http::response(['error' => ['code' => 'Request_UnsupportedQuery', 'filter' => $filter]], 400);
        }

        $top = (int) ($query['$top'] ?? 100);

        return Http::response(['value' => array_slice(array_values($users), 0, max(1, $top))]);
    }
}
