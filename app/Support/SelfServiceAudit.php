<?php

namespace App\Support;

use App\Http\Middleware\SelfServiceIdentity;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\SelfServiceSession;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Audit for the self-service page (/my): a console log row (shown as the
 * person's email; staff have no console account) and one JSON line on the
 * audit stream, source "self_service", with the fields a log alert needs:
 * email, oid (Entra object ID, once known), device (RustDesk ID), device_name
 * (the PC's hostname, else its alias, else the RustDesk ID), session, reason,
 * ip, cf_ip, country.
 *
 * Events: self_service.connect, self_service.end, self_service.denied and
 * self_service.password (the device password handed to the web client).
 */
class SelfServiceAudit
{
    public static function log(
        string $event,
        ?Request $request,
        ?string $email,
        ?Device $device = null,
        ?string $reason = null,
        ?SelfServiceSession $session = null,
    ): void {
        $country = strtoupper((string) $request?->header('Cf-IPCountry', ''));
        $country = preg_match('/^[A-Z0-9]{2}$/', $country) ? $country : null;
        $cfIp = (string) $request?->header('Cf-Connecting-IP', '');
        $cfIp = filter_var($cfIp, FILTER_VALIDATE_IP) !== false ? $cfIp : null;
        $deviceId = $device?->rustdesk_id;
        $deviceName = $device ? self::deviceName($device) : null;
        $target = $deviceId === null ? null
            : ($deviceName !== null && $deviceName !== $deviceId ? $deviceName.' (ID '.$deviceId.')' : $deviceId);
        $oid = $session?->entra_oid ?? $request?->attributes->get(SelfServiceIdentity::OID);

        $summary = match ($event) {
            'self_service.connect' => 'Self-service connect to '.$target,
            'self_service.end' => 'Self-service session to '.$target.' ended ('.$reason.')',
            'self_service.password' => 'Self-service: device password for '.$target.' handed to the web client',
            default => 'Self-service denied ('.$reason.')'.($target ? ' for '.$target : ''),
        };
        if ($request) {
            $summary .= ' from '.($cfIp ?? $request->ip()).($country ? ' ('.$country.')' : '');
        }

        try {
            ConsoleAudit::create([
                'user_id' => null,
                'username' => Str::limit($email ?? 'self-service', 250, ''),
                'action' => $event,
                'target_type' => $deviceId ? 'device' : null,
                'target_id' => $deviceId,
                'summary' => Str::limit($summary.(is_string($oid) && $oid !== '' ? ' [oid '.$oid.']' : ''), 250),
                'ip' => $request ? Str::limit((string) $request->ip(), 45, '') : null,
            ]);
        } catch (\Throwable) {
            // The stream line below still goes out; never fail the request over the log.
        }

        AuditLogStream::selfService($event, [
            'email' => $email,
            'oid' => is_string($oid) && $oid !== '' ? $oid : null,
            'device' => $deviceId,
            'device_name' => $deviceName,
            'session' => $session?->id,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'cf_ip' => $cfIp,
            'country' => $country,
            'path' => $request ? '/'.ltrim($request->path(), '/') : null,
        ]);
    }

    /** The PC's name for people: its hostname, else its alias, else the RustDesk ID. */
    public static function deviceName(Device $device): ?string
    {
        foreach ([$device->hostname, $device->alias, $device->rustdesk_id] as $name) {
            $name = trim((string) $name);
            if ($name !== '') {
                return $name;
            }
        }

        return null;
    }
}
