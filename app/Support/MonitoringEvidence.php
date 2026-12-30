<?php

namespace App\Support;

use App\Models\Agent;
use Illuminate\Support\Str;

/** Current evidence only. A fresh heartbeat need not contain fresh slow checks. */
final readonly class MonitoringEvidence
{
    public const ITEM_LIMITS = ['antivirus' => 8, 'encryption' => 32, 'smart' => 32];

    public const SERVICE_LIMIT = 64;

    public const SERVICE_FAILURES = ['stopped', 'missing'];

    private array $checks;

    private bool $staleServices;

    public bool $live;

    public bool $strict;

    public array $health;

    public array $rustdesk;

    public ?bool $rebootPending;

    public function __construct(Agent $agent, ?int $now = null, ?int $window = null)
    {
        $now ??= now()->timestamp;
        $this->live = $agent->enabled && $agent->isOnline($now, $window);
        $latest = $this->live ? ($agent->latest ?? []) : [];
        $this->strict = self::strictSnapshot($latest);
        $this->rustdesk = $this->strict ? ($latest['rustdesk'] ?? []) : [];
        $pending = $latest['reboot_pending'] ?? null;
        $this->rebootPending = is_bool($pending) && ($this->strict || $pending) ? $pending : null;

        $health = $latest['health'] ?? [];
        $collected = $health['collected_at'] ?? null;
        $stale = ! is_int($collected) || $collected > $now || $collected < $now - 86400;
        // Retain only the presence of a check, never stale service names or outcomes.
        $this->staleServices = $stale && (! empty($health['services'])
            || ! empty($health['services_incomplete']) || ! empty($health['services_unidentified_failure']));
        if ($stale) {
            $health = [];
        }
        if (! $this->strict) {
            $health = self::legacyFailures($health);
        }
        if (isset($health['updates']) && ! is_array($health['updates'])) {
            $health['updates'] = [];
        }
        foreach (['missing', 'failed'] as $field) {
            $count = $health['updates'][$field] ?? null;
            if (! self::validCount($count) || (! $this->strict && $count === 0)) {
                unset($health['updates'][$field]);
            }
        }
        $this->health = $health;
    }

    /** The strict normalizer always writes this key, even for an omitted version. */
    public static function strictSnapshot(?array $latest): bool
    {
        return array_key_exists('agent_version', $latest ?? []);
    }

    /** Older snapshots could coerce or drop evidence. Retain explicit negatives only. */
    private static function legacyFailures(array $health): array
    {
        if (($health['firewall'] ?? null) !== false) {
            unset($health['firewall']);
        }
        foreach (array_keys(self::ITEM_LIMITS) as $key) {
            if (isset($health[$key])) {
                $health[$key] = array_map(fn ($item) => array_filter((array) $item, fn ($v) => $v !== true), (array) $health[$key]);
            }
        }
        foreach ((array) ($health['services'] ?? []) as $i => $service) {
            if (($service['state'] ?? null) === 'running') {
                unset($health['services'][$i]['state']);
            }
        }

        return $health;
    }

    public function installedVersion(): ?string
    {
        $version = $this->rustdesk['version'] ?? null;

        return ($this->rustdesk['installed'] ?? null) === true && is_string($version) && trim($version) !== ''
            ? $version : null;
    }

    public static function validCount(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }

    public static function validServiceName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && mb_strlen($name) <= 128
            && Str::trim($name) === $name && preg_match('/[\p{Cc}"\'`;|&<>]/u', $name) === 0;
    }

    /** Explicit failure takes precedence over missing or malformed evidence. */
    public static function state(array $checks): string
    {
        if (in_array('failed', $checks, true)) {
            return 'failed';
        }

        return ! $checks || in_array('unknown', $checks, true) ? 'unknown' : 'ok';
    }

    public static function flag(mixed $value): string
    {
        return match ($value) {
            true => 'ok',
            false => 'failed',
            default => 'unknown',
        };
    }

    private function items(string $key, array $fields): string
    {
        $items = (array) ($this->health[$key] ?? []);
        $incomplete = count($items) > self::ITEM_LIMITS[$key] || ($this->health[$key.'_truncated'] ?? false);
        $checks = $incomplete ? ['unknown'] : [];
        foreach ($items as $item) {
            foreach ($fields as $field) {
                $checks[] = self::flag($item[$field] ?? null);
            }
        }

        return self::state($checks);
    }

    public function security(): array
    {
        return $this->checks ??= [
            'antivirus' => $this->items('antivirus', ['enabled', 'up_to_date']),
            'firewall' => self::flag($this->health['firewall'] ?? null),
            'encryption' => $this->items('encryption', ['encrypted']),
            'smart' => $this->items('smart', ['healthy']),
            'updates' => $this->updates(),
        ];
    }

    /** Acknowledgment suppresses alerts, never the service check itself. */
    public function serviceState(array $watched): ?string
    {
        if ($this->staleServices) {
            return 'unknown';
        }
        if (($this->health['services_unidentified_failure'] ?? false) === true) {
            return 'failed';
        }
        $services = (array) ($this->health['services'] ?? []);
        $incomplete = count($services) > self::SERVICE_LIMIT || ($this->health['services_incomplete'] ?? false);
        if (! $watched && ! $services && ! $incomplete) {
            return null;
        }

        $running = [];
        foreach ($services as $service) {
            $state = $service['state'] ?? null;
            if (in_array($state, self::SERVICE_FAILURES, true)) {
                return 'failed';
            }
            if ($state !== 'running' || ! self::validServiceName($service['name'] ?? null)) {
                $incomplete = true;
                continue;
            }
            $running[] = $service['name'];
        }
        foreach ($watched as $name) {
            if (! in_array($name, $running, true)) {
                return 'unknown';
            }
        }

        return $incomplete ? 'unknown' : 'ok';
    }

    private function updates(): string
    {
        $missing = $this->health['updates']['missing'] ?? null;
        $failed = $this->health['updates']['failed'] ?? null;
        if ($this->rebootPending === true || $missing > 0 || $failed > 0) {
            return 'failed';
        }

        return $this->rebootPending === false && $missing === 0 && $failed === 0 ? 'ok' : 'unknown';
    }
}
