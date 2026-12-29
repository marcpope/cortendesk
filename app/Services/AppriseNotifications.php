<?php

namespace App\Services;

use App\Support\Label;
use App\Models\Device;
use App\Models\DevicePresenceSnooze;
use App\Models\NotificationDelivery;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Small synchronous Apprise API client. It uses Laravel's HTTP client rather
 * than spawning a binary, keeping URLs and credentials out of process args.
 */
class AppriseNotifications
{
    public const MODE_CONFIG = 'config';

    public const MODE_URLS = 'urls';

    /** The translated name of an event, or the event code when it is unknown. */
    public static function eventLabel(string $event): string
    {
        return Label::get('event', $event, self::EVENTS[$event] ?? $event);
    }

    public const EVENTS = [
        'device.offline' => 'Device offline',
        'device.online' => 'Device recovered',
        'device.pending_approval' => 'Device pending approval',
        'console.login_failed' => 'Failed console login',
        'security.alarm' => 'Security alarm',
        'remote_connection.failure' => 'Repeated remote connection failure',
        'backup.completed' => 'Backup completed',
        'backup.failed' => 'Backup or off-site copy failed',
    ];

    /**
     * Apprise message type per event. Slack, Discord and the like colour the
     * message by it (issue #53). Apprise has four: info, success, warning,
     * failure. Anything unmapped, such as the settings test, is info.
     */
    public const TYPES = [
        'device.pending_approval' => 'warning',
        'device.offline' => 'info',
        'device.online' => 'success',
        'console.login_failed' => 'warning',
        'security.alarm' => 'failure',
        'remote_connection.failure' => 'failure',
        'backup.completed' => 'success',
        'backup.failed' => 'failure',
    ];

    /** Offline and recovery share a subject; a newer one makes an older one stale. */
    public const PRESENCE_EVENTS = ['device.offline', 'device.online'];

    /**
     * Events that can be limited to chosen groups or devices. Not pending
     * approval: that device was created a moment earlier, so no device list
     * can name it and its group is the default group (issue #109).
     */
    public const SCOPED_EVENTS = ['device.offline', 'device.online'];

    /** HTTP timeout on request paths, where a slow Apprise must not hold the worker. */
    public const REQUEST_TIMEOUT_SECONDS = 3;

    /** Sends in total, the first one included. */
    public const MAX_ATTEMPTS = 3;

    /** Wait before the second and the third send, in seconds. */
    public const RETRY_DELAYS = [60, 300];

    /** A failure older than this is not retried: the news is stale. */
    public const RETRY_WINDOW_MINUTES = 30;

    private bool $scheduled = false;

    private bool $scheduledStalled = false;

    /**
     * Send an enabled event. The subject scopes its cooldown (a silent device
     * must not suppress a different device's security event).
     */
    public function send(string $event, string $title, string $body, ?string $subject = null, ?Device $device = null): ?NotificationDelivery
    {
        $transport = $this->enabledTransport($event, $device);
        if ($transport === null) {
            return null;
        }

        $cooldown = max(0, min(1440, (int) $transport['apprise_cooldown_minutes'])) * 60;
        $key = 'apprise:cooldown:'.sha1($event.'|'.($subject ?? 'global'));

        if ($cooldown > 0 && ! Cache::add($key, true, $cooldown)) {
            // A minute-by-minute presence sweep would otherwise create a log
            // row for every suppressed tick. Delivery history records actual
            // attempts; the cache enforces quiet periods without audit noise.
            return null;
        }

        return $this->deliver($event, $title, $body, $subject, $transport);
    }

    /**
     * Queue a send to run once the response has been flushed to the client.
     *
     * Delivery is a synchronous HTTP call with a four-second worst case, so
     * anything on a request path uses this instead of send(). It matters most
     * where the caller is unauthenticated and repeatable: a failed sign-in that
     * blocks its own response lets someone spray usernames and hold a php-fpm
     * worker for four seconds a time.
     *
     * afterResponse() works on the sync queue because php-fpm flushes and
     * closes the connection first, so the wait lands on the worker rather than
     * on the person in front of the browser.
     */
    public function sendAfterResponse(string $event, string $title, string $body, ?string $subject = null, ?Device $device = null): void
    {
        // Cheap checks now, so a disabled or unconfigured install does not
        // register a terminating callback on every request that could send.
        if ($this->enabledTransport($event, $device) === null) {
            return;
        }

        dispatch(function () use ($event, $title, $body, $subject, $device): void {
            $this->send($event, $title, $body, $subject, $device);
        })->afterResponse();
    }

    /**
     * A copy for the scheduler, with the longer configured HTTP timeout.
     * Apprise answers only after it has posted to the destination, so a slow
     * Slack or SMTP hop can take longer than a request path can wait.
     */
    public function forScheduler(): static
    {
        $copy = clone $this;
        $copy->scheduled = true;
        $copy->scheduledStalled = false;

        return $copy;
    }

    /**
     * Re-send failed deliveries whose retry is due (issue #87).
     *
     * Runs inside the per-minute scheduler, so it is bounded: at most $limit
     * rows, no new send after $budgetSeconds, and it stops at the first
     * connection failure, since the rest would wait on the same endpoint.
     * Rows it skips stay due for the next run.
     *
     * @return Collection<int, NotificationDelivery> the rows it sent again
     */
    public function retryDue(int $limit = 10, int $budgetSeconds = 45): Collection
    {
        $started = hrtime(true);
        $resent = new Collection;

        NotificationDelivery::query()
            ->whereNotNull('next_retry_at')
            ->where('created_at', '<', now()->subMinutes(self::RETRY_WINDOW_MINUTES))
            ->update(['next_retry_at' => null, 'body' => null]);

        $due = NotificationDelivery::query()
            ->where('status', NotificationDelivery::STATUS_FAILED)
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', now())
            ->orderBy('next_retry_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($due as $delivery) {
            if ((hrtime(true) - $started) / 1e9 >= $budgetSeconds) {
                break;
            }

            // Claim by attempt count, so two overlapping runs cannot both send.
            $claimed = NotificationDelivery::query()
                ->whereKey($delivery->id)
                ->where('attempts', $delivery->attempts)
                ->whereNotNull('next_retry_at')
                ->update(['next_retry_at' => null]) === 1;

            if (! $claimed) {
                continue;
            }

            $device = in_array($delivery->event, self::PRESENCE_EVENTS, true) ? $this->subjectDevice($delivery) : null;
            if ($this->isSuperseded($delivery, $device)) {
                $delivery->forceFill(['status' => NotificationDelivery::STATUS_SUPERSEDED, 'next_retry_at' => null, 'body' => null])->save();

                continue;
            }

            $transport = $this->enabledTransport($delivery->event, $device);
            if ($transport === null || $delivery->body === null || ($device !== null && DevicePresenceSnooze::isActiveFor($device))) {
                $delivery->forceFill(['next_retry_at' => null, 'body' => null])->save();

                continue;
            }

            $outcome = $this->post($delivery->event, $delivery->title, $delivery->body, $transport);
            $attempts = $delivery->attempts + 1;
            $retryAt = $outcome['retryable'] ? $this->nextRetryAt($attempts) : null;

            $delivery->forceFill([
                'status' => $outcome['status'],
                'attempts' => $attempts,
                'next_retry_at' => $retryAt,
                'body' => $retryAt === null ? null : $delivery->body,
                'error' => $outcome['error'] === null ? null : mb_substr($outcome['error'], 0, 2_000),
            ])->save();

            $resent->push($delivery);

            if ($outcome['connection']) {
                break;
            }
        }

        return $resent;
    }

    /** Send a saved-config test regardless of the event switches. */
    public function test(): NotificationDelivery
    {
        return $this->deliver(
            'test',
            'CortenDesk notification test',
            'This is a test notification from '.config('app.name').'.',
            'settings-test',
            self::transport(),
        );
    }

    /** One statement for all values that must describe the same destination. */
    public static function transport(bool $lock = false, ?string $event = null): array
    {
        $defaults = [
            'apprise_delivery_mode' => self::MODE_CONFIG,
            'apprise_endpoint' => '',
            'apprise_config_key' => '',
            'apprise_urls' => '',
            'apprise_headers' => '',
        ];
        if ($event !== null) {
            $suffix = self::settingSuffix($event);
            $defaults += [
                'apprise_enabled' => '0',
                'apprise_event_'.$suffix => '0',
                'apprise_cooldown_minutes' => '15',
                'apprise_scope_'.$suffix => 'all',
                'apprise_scope_groups_'.$suffix => '[]',
                'apprise_scope_devices_'.$suffix => '[]',
            ];
        }
        $query = Setting::query()->whereIn('key', array_keys($defaults));
        if ($lock) {
            $query->lockForUpdate();
        }

        return array_replace($defaults, $query->pluck('value', 'key')->filter(fn ($value) => $value !== null)->all());
    }

    public function isConfigured(): bool
    {
        return $this->destination(self::transport()) !== null;
    }

    /** @return array{url: string, urls: ?array}|null */
    private function destination(#[\SensitiveParameter] array $transport): ?array
    {
        $endpoint = $this->secret($transport['apprise_endpoint']);
        if (! $this->validEndpoint($endpoint)) {
            return null;
        }

        $mode = $transport['apprise_delivery_mode'];
        $key = $this->secret($transport['apprise_config_key']);
        $urls = $mode === self::MODE_URLS ? $this->urls($transport['apprise_urls']) : null;
        if ($urls === [] || ($urls === null && trim($key) === '')) {
            return null;
        }

        return ['url' => $this->notifyUrl($endpoint, $mode, $key), 'urls' => $urls];
    }

    public function isEnabledFor(string $event): bool
    {
        return $this->enabledTransport($event) !== null;
    }

    /** Authorize this exact snapshot. Never look up the destination again before POST. */
    private function enabledTransport(string $event, ?Device $device = null): ?array
    {
        if (! array_key_exists($event, self::EVENTS)) {
            return null;
        }

        $transport = self::transport(event: $event);
        if ($transport['apprise_enabled'] !== '1'
            || $transport['apprise_event_'.self::settingSuffix($event)] !== '1'
            || ! $this->allowsDevice($event, $device, $transport)
            || $this->destination($transport) === null) {
            return null;
        }

        return $transport;
    }

    /**
     * Redact transport credentials from delivery failures and UI/audit strings.
     * The method is public so callers adding user-visible diagnostics can use
     * the same single safe transformation.
     */
    public static function redact(string $value): string
    {
        // Keep transport details out of persistent logs. Apprise destinations use
        // many non-HTTP schemes and commonly place tokens in their path, so the
        // whole URI is removed rather than trying to preserve a "safe" prefix.
        $value = preg_replace(
            '~\b[a-z][a-z0-9+.-]*://[^\s"\']+~i',
            '[redacted URL]',
            $value,
        ) ?? '[redacted error]';

        // Error responses are often JSON. Redact quoted sensitive keys before
        // the generic key=value pass so echoed credentials never reach the
        // delivery table, logs, or Settings UI.
        $value = preg_replace(
            '/("(?:token|secret|password|authorization|api[_-]?key|access[_-]?token)"\s*:\s*)"(?:\\\\.|[^"\\\\])*"/i',
            '$1"[redacted]"',
            $value,
        ) ?? '[redacted error]';

        return preg_replace(
            '/\b(token|secret|password|authorization|api[_-]?key|access[_-]?token)\s*[=:]\s*[^\s,;]+/i',
            '$1=[redacted]',
            $value,
        ) ?? '[redacted error]';
    }

    private function deliver(string $event, string $title, string $body, ?string $subject, #[\SensitiveParameter] array $transport): NotificationDelivery
    {
        $outcome = $this->post($event, $title, $body, $transport);

        // The settings test reports straight back to the person who clicked
        // it, so only real events are queued for a retry.
        $retry = $outcome['retryable'] && array_key_exists($event, self::EVENTS);

        return $this->record($event, $title, $subject, $outcome['status'], $outcome['error'], $retry ? $body : null);
    }

    /**
     * One best-effort POST. Failures are contained and never change API or
     * authentication responses. Timeouts, connection errors, HTTP 429, 424
     * and 5xx are worth retrying; other 4xx mean the request itself is
     * wrong. The Apprise API answers 424 when it reached Apprise but a
     * destination such as Slack failed, which is the transient case (#87).
     *
     * @return array{status: string, error: ?string, retryable: bool, connection: bool}
     */
    private function post(string $event, string $title, string $body, #[\SensitiveParameter] array $transport): array
    {
        $headers = null;
        try {
            $destination = $this->destination($transport);
            if ($destination === null) {
                return ['status' => NotificationDelivery::STATUS_FAILED, 'error' => 'Apprise is not configured.', 'retryable' => false, 'connection' => false];
            }

            $url = $destination['url'];
            $headers = AppriseHeaders::forUrl($url, $transport['apprise_headers']);
            if ($headers === null) {
                return ['status' => NotificationDelivery::STATUS_FAILED, 'error' => __('settings.apprise_headers_target'), 'retryable' => false, 'connection' => false];
            }

            $response = Http::acceptJson()
                ->when($headers !== [], fn ($request) => $request->withoutRedirecting()->withHeaders($headers))
                ->asJson()
                ->timeout($this->timeoutSeconds())
                ->connectTimeout($this->scheduled ? min(3, $this->timeoutSeconds()) : 1)
                ->post($url, $this->payload($event, $title, $body, $destination['urls']));

            if ($response->successful()) {
                return ['status' => NotificationDelivery::STATUS_SENT, 'error' => null, 'retryable' => false, 'connection' => false];
            }

            $status = $response->status();

            return [
                'status' => NotificationDelivery::STATUS_FAILED,
                // A proxy can echo a credential anywhere, even encoded or split over several lines.
                'error' => $headers !== [] ? 'Apprise returned HTTP '.$status.'.'
                    : self::redact('Apprise returned HTTP '.$status.'. '.(string) $response->body()),
                'retryable' => $status === 429 || $status === 424 || $status >= 500,
                'connection' => false,
            ];
        } catch (Throwable $e) {
            // Never pass transport exceptions or their text through with custom headers.
            $connection = $e instanceof ConnectionException;
            $error = $headers === [] ? self::redact($e->getMessage())
                : ($connection ? 'Apprise connection failed.' : 'Apprise notification delivery failed.');
            Log::warning('Apprise notification delivery failed.', ['event' => $event, 'error' => $error]);

            if ($connection) {
                // One stalled endpoint per run is enough: later scheduled sends in
                // the same run fall back to the short timeout, so a sweep that
                // finds many devices offline cannot outlast its overlap lock.
                $this->scheduledStalled = $this->scheduled;
            }

            return ['status' => NotificationDelivery::STATUS_FAILED, 'error' => $error, 'retryable' => $connection, 'connection' => $connection];
        }
    }

    private function timeoutSeconds(): int
    {
        if (! $this->scheduled || $this->scheduledStalled) {
            return self::REQUEST_TIMEOUT_SECONDS;
        }

        return max(1, min(60, (int) config('cortendesk.notifications.scheduled_timeout', 15)));
    }

    /** When to send again after $attemptsMade sends, or null when done. */
    private function nextRetryAt(int $attemptsMade): ?Carbon
    {
        if ($attemptsMade >= self::MAX_ATTEMPTS) {
            return null;
        }

        // Rounded down to the minute so the per-minute scheduler picks it up
        // on the run the delay points at rather than one run later.
        return now()->addSeconds(self::RETRY_DELAYS[$attemptsMade - 1])->startOfMinute();
    }

    /**
     * A retry is stale once a newer delivery exists for the same subject and
     * event (offline and recovery count as one), or once the device's
     * presence no longer matches what the message says.
     */
    private function isSuperseded(NotificationDelivery $delivery, ?Device $device): bool
    {
        $presence = in_array($delivery->event, self::PRESENCE_EVENTS, true);

        if ($delivery->subject !== null && NotificationDelivery::query()
            ->where('subject', $delivery->subject)
            ->whereIn('event', $presence ? self::PRESENCE_EVENTS : [$delivery->event])
            ->where('id', '>', $delivery->id)
            ->exists()) {
            return true;
        }

        if (! $presence) {
            return false;
        }

        return $device === null
            || ($delivery->event === 'device.offline' ? $device->isOnline() : ! $device->isOnline());
    }

    private function subjectDevice(NotificationDelivery $delivery): ?Device
    {
        $subject = (string) $delivery->subject;

        return str_starts_with($subject, 'device:')
            ? Device::query()->where('rustdesk_id', substr($subject, 7))->first()
            : null;
    }

    /** @return array<string, mixed> */
    private function payload(string $event, string $title, string $body, #[\SensitiveParameter] ?array $urls): array
    {
        $payload = [
            'title' => $title,
            'body' => $body,
            'type' => self::TYPES[$event] ?? 'info',
        ];

        if ($urls !== null) {
            $payload['urls'] = $urls;
        }

        return $payload;
    }

    /** Validate before Settings writes anything. Null preserves the ciphertext; an empty string removes it. */
    public function prepareHeaders(
        #[\SensitiveParameter] array $rows,
        bool $clear,
        #[\SensitiveParameter] string $endpoint,
        string $mode,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] array $transport,
    ): ?string {
        $url = $this->notifyUrl(
            $endpoint !== '' ? $endpoint : $this->secret($transport['apprise_endpoint']),
            $mode,
            $key !== '' ? $key : $this->secret($transport['apprise_config_key']),
        );
        $headers = AppriseHeaders::parse($rows, $url);
        if ($headers === null || ($clear && $headers !== [])) {
            throw ValidationException::withMessages(['appriseHeadersSet' => __('settings.apprise_headers_invalid')]);
        }
        if ($clear) {
            return '';
        }
        if ($headers === []) {
            if (AppriseHeaders::forUrl($url, $transport['apprise_headers']) === null) {
                throw ValidationException::withMessages(['appriseHeadersSet' => __('settings.apprise_headers_target')]);
            }

            return null;
        }

        // A masked endpoint may have changed in another tab. Require the operator
        // to name the intended recipient when supplying new credentials.
        if (! $this->validEndpoint($endpoint)) {
            throw ValidationException::withMessages(['appriseHeadersSet' => __('settings.apprise_headers_target')]);
        }

        $rows = array_map(null, array_keys($headers), array_values($headers));

        return Crypt::encryptString(json_encode(compact('url', 'rows'), JSON_THROW_ON_ERROR));
    }

    private function notifyUrl(#[\SensitiveParameter] string $endpoint, string $mode, #[\SensitiveParameter] string $key): string
    {
        $parts = parse_url($endpoint);

        // Some self-hosted APIs protect the route with a query string. Put
        // it AFTER the /notify path, never inside the config key path.
        $base = ($parts['scheme'] ?? 'https').'://';
        if (isset($parts['user']) || isset($parts['pass'])) {
            $base .= rawurlencode((string) ($parts['user'] ?? ''));
            if (isset($parts['pass'])) {
                $base .= ':'.rawurlencode((string) $parts['pass']);
            }
            $base .= '@';
        }
        $base .= $parts['host'] ?? '';
        if (isset($parts['port'])) {
            $base .= ':'.$parts['port'];
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/').'/notify';
        if ($mode !== self::MODE_URLS) {
            $path .= '/'.rawurlencode($key);
        }

        return $base.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** @return list<string> */
    private function urls(#[\SensitiveParameter] string $stored): array
    {
        $decoded = json_decode($this->secret($stored), true);

        return is_array($decoded)
            ? array_values(array_filter(array_map('trim', $decoded), fn ($url) => is_string($url) && $url !== ''))
            : [];
    }

    private function secret(#[\SensitiveParameter] string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            // Existing plaintext values are ignored rather than accidentally
            // copied into a URL/error path. Operators can re-save securely.
            return '';
        }
    }

    private static function settingSuffix(string $event): string
    {
        return str_replace(['.', '-'], '_', $event);
    }

    private function allowsDevice(string $event, ?Device $device, #[\SensitiveParameter] array $transport): bool
    {
        $suffix = self::settingSuffix($event);
        if ($device === null
            || ! in_array($event, self::SCOPED_EVENTS, true)
            || $transport['apprise_scope_'.$suffix] !== 'selected') {
            return true;
        }

        $groupIds = json_decode((string) $transport['apprise_scope_groups_'.$suffix], true);
        $deviceIds = json_decode((string) $transport['apprise_scope_devices_'.$suffix], true);
        $groups = array_map('intval', is_array($groupIds) ? $groupIds : []);
        $devices = array_map('intval', is_array($deviceIds) ? $deviceIds : []);

        return in_array((int) $device->id, $devices, true)
            || ($device->device_group_id !== null && in_array((int) $device->device_group_id, $groups, true));
    }

    private function validEndpoint(string $endpoint): bool
    {
        $parts = parse_url($endpoint);

        return is_array($parts)
            && isset($parts['host'])
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true);
    }

    private function record(string $event, string $title, ?string $subject, string $status, ?string $error = null, ?string $retryBody = null): NotificationDelivery
    {
        $retryAt = $retryBody === null ? null : $this->nextRetryAt(1);

        return NotificationDelivery::create([
            'event' => $event,
            'subject' => $subject,
            'status' => $status,
            'attempts' => 1,
            'next_retry_at' => $retryAt,
            'title' => self::redact($title),
            'body' => $retryAt === null ? null : $retryBody,
            'error' => $error === null ? null : mb_substr(self::redact($error), 0, 2_000),
        ]);
    }
}
