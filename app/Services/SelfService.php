<?php

namespace App\Services;

use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\SelfServiceSession;
use App\Support\SelfServiceAudit;
use Illuminate\Http\Request;

/**
 * Self-service remote (/my): the checks every request repeats and the end of
 * a session. See docs/self-service-remote.md.
 */
class SelfService
{
    public static function enabled(): bool
    {
        return (bool) config('cortendesk.self_service.enabled');
    }

    /** The public base URL (scheme://host[:port]), or '' when unset or unusable. */
    public static function publicUrl(): string
    {
        $url = (string) config('cortendesk.self_service.public_url');
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['https', 'http'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (($parts['path'] ?? '') !== '' && ($parts['path'] ?? '') !== '/')) {
            return '';
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * The WebSocket URLs the self-service page dials: always on the public
     * address, never the console's (APP_URL or CORTENDESK_WS_*_URL).
     *
     * @return array{0: string, 1: string}
     */
    public static function wsUrls(): array
    {
        $base = self::publicUrl();
        $ws = preg_replace('~^http~', 'ws', $base);

        return [$ws.'/ws/id', $ws.'/ws/relay'];
    }

    /** The web client's own ID for a session: web-* so an ID whitelist of web-* admits it. */
    public static function myId(SelfServiceSession $session): string
    {
        return 'web-self-'.$session->id;
    }

    public static function maxMinutes(): int
    {
        return (int) config('cortendesk.self_service.max_minutes', 480);
    }

    /**
     * Why the person with Entra object ID $oid may not reach $device right
     * now, or null when they may. The same checks as
     * Device::scopeSelfServiceFor, spelled out for the log.
     */
    public static function refusal(?Device $device, string $oid): ?string
    {
        return match (true) {
            $device === null || $device->trashed() => 'unknown_device',
            $device->status !== Device::STATUS_ACTIVE => 'device_not_approved',
            ! $device->isRemoteOwner($oid) => 'not_owner',
            ! $device->remote_enabled => 'remote_disabled',
            default => null,
        };
    }

    /**
     * Who else (their email) is connected to this device from /my right now,
     * or null. One
     * self-service session per device: a second owner waits until the first
     * disconnects (or their page stops pinging and the sweep ends it).
     */
    public static function inUseBy(Device $device, string $oid): ?string
    {
        return SelfServiceSession::query()->live()
            ->where('device_id', $device->id)
            ->where(fn ($q) => $q->whereNull('entra_oid')->orWhere('entra_oid', '!=', $oid))
            ->orderByDesc('id')
            ->value('email');
    }

    /**
     * End a session: mark it, ask the device to close every connection the
     * session's web client opened (it does so at its next heartbeat, whatever
     * the browser does), and log it.
     */
    public static function end(SelfServiceSession $session, string $reason, ?Request $request = null): void
    {
        if ($session->ended_at !== null) {
            return;
        }
        $session->end($reason);

        $device = $session->device;
        if ($device) {
            AuditConnection::query()
                ->where('rustdesk_id', $device->rustdesk_id)
                ->where('from_peer', self::myId($session))
                ->whereNull('closed_at')
                ->whereNull('disconnect_requested_at')
                ->update(['disconnect_requested_at' => now(), 'disconnect_sent_at' => null]);
        }

        SelfServiceAudit::log('self_service.end', $request, $session->email, $device, $reason, $session);
    }

    /**
     * End sessions nobody is pinging any more, or past their maximum length
     * (scheduled every minute). A page that stops pinging, because the
     * browser died or its Access session ended, is cut here.
     */
    public static function sweep(): int
    {
        $count = 0;
        SelfServiceSession::query()
            ->with('device')
            ->whereNull('ended_at')
            ->where(fn ($q) => $q->where('expires_at', '<=', now())
                ->orWhere('last_seen_at', '<=', now()->subSeconds(SelfServiceSession::LIVE_SECONDS)))
            ->orderBy('id')
            ->each(function (SelfServiceSession $session) use (&$count) {
                self::end($session, $session->isExpired() ? 'max_duration' : 'no_ping');
                $count++;
            });

        return $count;
    }
}
