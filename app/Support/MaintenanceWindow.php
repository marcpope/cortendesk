<?php

namespace App\Support;

use App\Models\AgentCommand;

/** Additional dispatch restriction only; never authorizes or creates commands. */
final class MaintenanceWindow
{
    private const RANGE = '/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun) ((?:[01]\d|2[0-3]):[0-5]\d)-((?:[01]\d|2[0-3]):[0-5]\d)$/D';

    public static function configured(): bool
    {
        return config('monitoring_policy.maintenance_utc', '') !== '';
    }

    public static function allows(AgentCommand $command): bool
    {
        if (! self::configured()) {
            return true;
        }
        if (! $command->expires_at || $command->expires_at->lte(now())) {
            return false;
        }
        if (! in_array($command->type, [...AgentCommand::ACTIONS, AgentCommand::AGENT_UPDATE], true)) {
            return false;
        }
        $delay = $command->type === AgentCommand::REBOOT ? ($command->params['delay'] ?? 0) : 0;

        return is_int($delay) && $delay >= 0 && $delay <= 86400 && self::open($delay);
    }

    /** Invalid configuration is neither a disabled nor an open schedule. */
    public static function ranges(): ?array
    {
        $schedule = config('monitoring_policy.maintenance_utc');
        if (! is_string($schedule)) {
            return null;
        }
        $ranges = [];
        foreach (explode(',', $schedule) as $range) {
            if (! preg_match(self::RANGE, trim($range), $parts) || $parts[2] === $parts[3]) {
                return null;
            }
            $ranges[] = [$parts[1], $parts[2], $parts[3]];
        }

        return $ranges;
    }

    /** Start inclusive, end exclusive. An invalid entry closes the entire schedule. */
    public static function open(int $delay = 0): bool
    {
        if (! self::configured()) {
            return true;
        }

        $now = now('UTC')->toImmutable();
        foreach (self::ranges() ?? [] as [$day, $start, $end]) {
            // An overnight interval can have started yesterday, including across Sunday.
            $date = $day === $now->format('D') ? $now : $now->subDay();
            if ($date->format('D') !== $day) {
                continue;
            }
            $from = $date->setTimeFromTimeString($start);
            $until = $date->setTimeFromTimeString($end);
            if ($start > $end) {
                $until = $until->addDay();
            }
            if ($now >= $from && $now->addSeconds($delay) < $until) {
                return true;
            }
        }

        return false;
    }
}
