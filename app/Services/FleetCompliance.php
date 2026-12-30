<?php

namespace App\Services;

use App\Models\Agent;
use App\Support\Monitoring;
use App\Support\MonitoringEvidence;
use Illuminate\Support\Collection;

/** Read-only. The caller supplies only agents the viewer may see. */
final class FleetCompliance
{
    /** @param  Collection<int, Agent>  $agents */
    public function report(Collection $agents): array
    {
        $targets = array_filter([
            'agent' => config('monitoring_policy.min_agent'),
            'rustdesk' => config('monitoring_policy.min_rustdesk'),
        ], fn ($value) => $value !== null && $value !== '');
        $headings = [];
        foreach ($targets as $name => $target) {
            $label = $name === 'agent' ? __('monitoring.agent') : __('devices.rustdesk');
            $headings[$name] = $label.' ≥ '.(self::version($target) ?? '?');
        }
        if (! $targets) {
            $headings['version'] = __('common.version');
        }
        $headings['updates'] = __('monitoring.fleet_updates');
        $headings['health'] = __('monitoring.fleet_checks');

        $now = now()->timestamp;
        $window = Monitoring::onlineWindow();
        $counts = ['ok' => 0, 'failed' => 0, 'unknown' => 0];
        $rows = [];
        foreach ($agents as $agent) {
            $checks = array_fill_keys(array_keys($headings), 'unknown');
            $evidence = new MonitoringEvidence($agent, $now, $window);
            if ($evidence->live) {
                $checks = array_replace($checks, self::evaluate($agent, $targets, $evidence));
            }
            $state = MonitoringEvidence::state($checks);
            $counts[$state]++;
            $rows[$agent->id] = ['checks' => $checks, 'state' => $state];
        }

        return compact('headings', 'counts', 'rows');
    }

    private static function evaluate(Agent $agent, array $targets, MonitoringEvidence $evidence): array
    {
        $latest = $agent->latest ?? [];
        $versions = [
            'agent' => $latest['agent_version'] ?? null,
            'rustdesk' => $evidence->installedVersion(),
        ];
        $checks = [];
        foreach ($targets as $name => $target) {
            $actual = $versions[$name];
            if (self::version($actual) && self::version($target)) {
                $checks[$name] = version_compare($actual, $target, '>=') ? 'ok' : 'failed';
            }
        }

        $security = $evidence->security();
        $checks['updates'] = $security['updates'];
        unset($security['updates']);

        // Firewall is required; optional platform checks count only when supplied.
        $health = array_intersect_key($security, $evidence->health + ['firewall' => null]);
        if (($services = $evidence->serviceState($agent->watch_services ?? [])) !== null) {
            $health[] = $services;
        }
        $checks['health'] = MonitoringEvidence::state($health);

        return $checks;
    }

    private static function version(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{1,6}\.\d{1,6}\.\d{1,6}$/D', $value) ? $value : null;
    }
}
