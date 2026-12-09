<?php

namespace App\Services;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use App\Models\SelfServiceSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Who may reach a device from the self-service page (/my), and whether they
 * may now (docs/self-service-remote.md). Owners are Entra users, matched by
 * object ID; email, UPN, mail and name are labels. The only writer of a
 * device's owners and remote flag: every change is audited, and access taken
 * away ends the open sessions it covered at once.
 *
 * An owner, as the console form holds it:
 *   ['key', 'oid', 'email', 'upn', 'mail', 'display_name', 'label']
 * key is the object ID, or "email:<email>" for a row without one (from
 * before object IDs; it grants nothing until IT sets the object ID).
 */
class RemoteOwners
{
    /** Windows accounts that are never a person. */
    private const BUILT_IN = ['administrator', 'admin', 'guest', 'system', 'defaultaccount', 'wdagutilityaccount', 'defaultuser0'];

    /** How long a Windows user -> Entra user suggestion is kept (seconds). */
    public const SUGGESTION_TTL = 600;

    /** A valid owner email, normalised, or null. */
    public static function normalize(?string $email): ?string
    {
        $email = Device::normalizeRemoteEmail($email);

        return $email !== null && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : null;
    }

    /** A form owner from an Entra user (EntraDirectory shape). */
    public static function fromUser(array $user): array
    {
        $email = $user['mail'] ?: $user['upn'] ?: $user['oid'];

        return self::owner([
            'oid' => $user['oid'],
            'email' => mb_strtolower((string) $email),
            'upn' => $user['upn'] ?? null,
            'mail' => $user['mail'] ?? null,
            'display_name' => $user['display_name'] ?? null,
        ]);
    }

    /** A form owner from a stored row. */
    public static function fromRow(DeviceRemoteOwner $row): array
    {
        return self::owner([
            'oid' => $row->entra_oid,
            'email' => $row->email,
            'upn' => $row->upn,
            'mail' => $row->mail,
            'display_name' => $row->display_name,
        ]);
    }

    private static function owner(array $o): array
    {
        $row = new DeviceRemoteOwner([
            'entra_oid' => $o['oid'], 'email' => $o['email'], 'upn' => $o['upn'],
            'mail' => $o['mail'], 'display_name' => $o['display_name'],
        ]);

        return [
            'key' => $row->ownerKey(),
            'oid' => $o['oid'],
            'email' => $o['email'],
            'upn' => $o['upn'],
            'mail' => $o['mail'],
            'display_name' => $o['display_name'],
            'label' => $row->label(),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function ownersOf(Device $device): array
    {
        return $device->remoteOwners->map(fn (DeviceRemoteOwner $r) => self::fromRow($r))->values()->all();
    }

    /**
     * Replace a device's owners and remote flag. The flag needs at least one
     * owner: with none, remote access is off. True when anything changed.
     * Owners are form owners (fromUser / fromRow), compared by key; a key that
     * is not already stored must be an Entra object ID.
     *
     * @param  list<array<string, mixed>>  $owners
     */
    public static function save(Device $device, array $owners, bool $enabled): bool
    {
        $wanted = [];
        foreach ($owners as $o) {
            $key = (string) ($o['key'] ?? '');
            if ($key !== '') {
                $wanted[$key] = $o;
            }
        }

        $existing = $device->remoteOwners()->get()->keyBy(fn (DeviceRemoteOwner $r) => $r->ownerKey());
        $added = array_filter($wanted, fn ($o, $key) => ! $existing->has($key) && EntraDirectory::isOid($key)
            && $key === ($o['oid'] ?? null), ARRAY_FILTER_USE_BOTH);
        $removed = $existing->reject(fn ($r, $key) => isset($wanted[$key]));
        $enabled = $enabled && (count($existing) - count($removed) + count($added)) > 0;

        $oldEnabled = (bool) $device->remote_enabled;
        if ($added === [] && $removed->isEmpty() && $oldEnabled === $enabled) {
            return false;
        }

        DB::transaction(function () use ($device, $added, $removed, $enabled) {
            if ($removed->isNotEmpty()) {
                DeviceRemoteOwner::query()->whereIn('id', $removed->pluck('id'))->delete();
            }
            foreach ($added as $oid => $o) {
                DeviceRemoteOwner::create([
                    'device_id' => $device->id,
                    'entra_oid' => $oid,
                    'email' => mb_substr((string) ($o['email'] ?: $oid), 0, 254),
                    'upn' => self::label($o['upn'] ?? null, 254),
                    'mail' => self::label($o['mail'] ?? null, 254),
                    'display_name' => self::label($o['display_name'] ?? null, 255),
                    'resolved_at' => now(),
                ]);
            }
            $device->forceFill(['remote_enabled' => $enabled])->save();
        });
        $device->unsetRelation('remoteOwners');

        $id = $device->rustdesk_id;
        foreach ($added as $oid => $o) {
            ConsoleAudit::record('device.remote-owner.add', 'Remote access owner added to '.$id.': '.self::auditName($o['email'] ?? '', $oid), 'device', $id);
        }
        foreach ($removed as $row) {
            ConsoleAudit::record('device.remote-owner.remove', 'Remote access owner removed from '.$id.': '.self::auditName($row->email, $row->entra_oid), 'device', $id);
        }
        if ($oldEnabled !== $enabled) {
            ConsoleAudit::record('device.remote-access', 'Remote access for '.$id.' turned '.($enabled ? 'on' : 'off'), 'device', $id);
        }

        // Off ends everyone's session; a removed owner ends only theirs.
        $removedOids = $removed->pluck('entra_oid')->filter()->values()->all();
        SelfServiceSession::query()->with('device')
            ->where('device_id', $device->id)->whereNull('ended_at')
            ->when($enabled, fn ($q) => $q->whereIn('entra_oid', $removedOids === [] ? [''] : $removedOids))
            ->get()
            ->each(fn (SelfServiceSession $s) => SelfService::end($s, 'console_change'));

        return true;
    }

    private static function label(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function auditName(?string $email, ?string $oid): string
    {
        return trim((string) $email).($oid ? ' (oid '.$oid.')' : ' (unresolved)');
    }

    /**
     * The Windows user a device reports, without domain or realm, or null
     * when there is none or it is a built-in account. DOMAIN\user and
     * user@realm become user.
     */
    public static function windowsUser(Device $device): ?string
    {
        $user = mb_strtolower(trim((string) $device->username));
        $slash = strrpos($user, '\\');
        $user = $slash === false ? $user : substr($user, $slash + 1);
        $user = explode('@', $user)[0];

        return preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $user) && ! in_array($user, self::BUILT_IN, true) ? $user : null;
    }

    /**
     * The Entra user a device's signed-in Windows user suggests (by
     * on-premises account name, else <user>@<domain> as UPN or mail), or
     * null. Never throws: no suggestion when Graph cannot answer or the admin
     * has no delegated token.
     */
    public static function suggestFor(Device $device): ?array
    {
        $user = self::windowsUser($device);
        if ($user === null) {
            return null;
        }
        $domain = self::suggestionDomain();
        $key = 'cortendesk:entra:suggest:'.sha1($user.'@'.$domain);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['user'] ?? null;
        }

        try {
            $directory = app(EntraDirectory::class);
            $found = $directory->bySamAccountName($user);
            if ($found === null && $domain !== '') {
                $found = $directory->find($user.'@'.$domain);
                $found = $found && $found['enabled'] && $found['member'] ? $found : null;
            }
        } catch (EntraSignInRequired) {
            return null; // the form says to sign in again
        } catch (EntraUnavailable) {
            // Not asked again on every render while Graph is down.
            Cache::put($key, ['user' => null], 60);

            return null;
        }
        Cache::put($key, ['user' => $found], self::SUGGESTION_TTL);

        return $found;
    }

    /** CORTENDESK_SELF_SERVICE_OWNER_DOMAIN, else the domain most owners already have. */
    public static function suggestionDomain(): string
    {
        $configured = mb_strtolower(trim((string) config('cortendesk.self_service.owner_domain', '')));
        if ($configured !== '') {
            return $configured;
        }

        return mb_strtolower((string) DeviceRemoteOwner::query()
            ->selectRaw("SUBSTRING_INDEX(COALESCE(upn, email), '@', -1) as domain, COUNT(*) as n")
            ->groupBy('domain')->orderByDesc('n')->orderBy('domain')
            ->value('domain'));
    }
}
