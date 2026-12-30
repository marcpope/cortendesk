<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
use App\Models\AuditFileTransfer;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Support\Label;
use App\Support\Monitoring;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Queries shared by the log excerpts and timeline for an already visible device. */
final class DeviceActivity
{
    public const LIMIT = 20;

    private const DEVICE_NOTICES = ['device.offline', 'device.online', 'device.pending_approval', 'remote_connection.failure'];

    private const DEVICE_CHANGES = [
        'device.update', 'device.approve', 'device.reject', 'device.enable', 'device.disable',
        'device.initiate', 'device.assign', 'device.release-id', 'device.delete', 'device.restore',
    ];

    private const AGENT_CHANGES = [
        'agent.enroll', 'agent.re-enroll', 'agent.enable', 'agent.disable', 'agent.watch-services',
        'agent.issue-ack', 'agent.issue-restore',
    ];

    /** The tab and timeline must agree, even after a link or permission change. */
    public readonly ?Agent $agent;

    public function __construct(private Device $device, private User $viewer)
    {
        $this->agent = $viewer->consoleAllows('monitoring') && Monitoring::enabled()
            ? Agent::query()->visibleTo($viewer)->where('device_id', $device->id)
                ->first(['id', 'last_seen_at', 'inventory_at'])
            : null;
    }

    public function connections(): Builder
    {
        return $this->both(AuditConnection::query());
    }

    public function transfers(): Builder
    {
        return $this->both(AuditFileTransfer::query());
    }

    public function alarms(): Builder
    {
        return AlarmLog::where('rustdesk_id', $this->device->rustdesk_id);
    }

    private function deviceAlarms(): Builder
    {
        return $this->alarms()->where('rustdesk_id', '!=', AlarmLog::CONSOLE_SOURCE)->where('typ', '<', 100);
    }

    /**
     * Log rows for sessions to this device and, since #149, sessions it
     * started (it is the controlling peer). Outgoing rows are scoped like the
     * logs: a user who sees only some devices sees only sessions to those.
     */
    private function both(Builder $query): Builder
    {
        $user = $this->viewer;
        $device = $this->device;

        return $query->where(fn (Builder $q) => $q
            ->where('rustdesk_id', $device->rustdesk_id)
            ->orWhere(fn (Builder $q) => $q
                ->where('from_peer', $device->rustdesk_id)
                ->when(! $user->seesAllDevices(), fn (Builder $q) => $q->whereIn(
                    'rustdesk_id',
                    Device::query()->visibleTo($user)->select('rustdesk_id')
                ))));
    }

    /**
     * Apprise deliveries about this device. Device events carry
     * "device:<rustdesk id>" as their subject; security alarms carry
     * "alarm:<alarm id>", matched through this device's recent alarms.
     */
    public function notifications(bool $timeline = false): Builder
    {
        $alarms = $timeline ? $this->sinceRegistration($this->deviceAlarms()) : $this->alarms();
        $alarmSubjects = $alarms->latest('id')->limit(100)->get(['id', 'rustdesk_id'])
            ->whereStrict('rustdesk_id', $this->device->rustdesk_id)
            ->map(fn (AlarmLog $alarm) => 'alarm:'.$alarm->id)->all();

        return NotificationDelivery::query()
            ->whereIn('subject', ['device:'.$this->device->rustdesk_id, ...$alarmSubjects]);
    }

    /** @return Collection<int, array{at: Carbon, label: string, icon: string}> */
    public function timeline(): Collection
    {
        $events = collect();
        $add = static function (?Carbon $at, string $label, string $icon = 'ri-settings-3-line') use ($events): void {
            if ($at !== null) {
                $events->push(compact('at', 'label', 'icon'));
            }
        };
        $add($this->device->created_at, __('devices.timeline_created'), 'ri-computer-line');
        $add($this->device->last_online_at, __('devices.last_seen'), 'ri-pulse-line');

        if ($this->viewer->consoleAllows('audit')) {
            $this->operationalEvents($add);
        }

        if ($this->viewer->consoleAllows('audit', 'rw')) {
            $this->changes('device', $this->device->rustdesk_id, self::DEVICE_CHANGES, $add);
        }

        $agent = $this->agent;
        if ($agent) {
            // The current link doesn't establish which device was linked at enrollment.
            $agentEvent = static function (?Carbon $at, string $event) use ($add): void {
                $add($at, __('devices.timeline_agent', ['event' => $event]), 'ri-dashboard-3-line');
            };
            $agentEvent($agent->last_seen_at, __('monitoring.col_last_seen'));
            $agentEvent($agent->inventory_at, __('devices.timeline_inventory'));
            if ($this->viewer->consoleAllows('audit', 'rw')) {
                $this->changes('agent', (string) $agent->id, self::AGENT_CHANGES, $agentEvent);
            }
        }

        return $events->sortByDesc('at')->take(self::LIMIT)->values();
    }

    private function changes(string $type, string $target, array $actions, callable $add): void
    {
        $query = ConsoleAudit::query()->where('target_type', $type)->where('target_id', $target)
            ->whereIn('action', $actions);

        foreach ($this->recent($query, deviceHistory: $type === 'device')->get(['created_at', 'action', 'target_type', 'target_id']) as $row) {
            // Database collations may ignore case or trailing spaces.
            if ($row->target_type === $type && $row->target_id === $target && in_array($row->action, $actions, true)) {
                $add($row->created_at, __(Label::key('audit_action', $row->action)));
            }
        }
    }

    /** Filter exact references as well as the database's potentially loose text matches. */
    private function peerEvents(Builder $query): Collection
    {
        $id = $this->device->rustdesk_id;

        return $this->recent($query)->get(['created_at', 'rustdesk_id', 'from_peer'])
            ->filter(fn ($row) => $row->rustdesk_id === $id || $row->from_peer === $id);
    }

    private function operationalEvents(callable $add): void
    {
        $id = $this->device->rustdesk_id;
        foreach ($this->peerEvents($this->connections()) as $row) {
            // created_at can be pre-auth; it never proves a successful session.
            $label = match (true) {
                $row->rustdesk_id !== $id => __('devices.timeline_outgoing'),
                blank($row->from_peer) => __('devices.timeline_attempt'),
                default => __('devices.timeline_incoming'),
            };
            $add($row->created_at, $label, 'ri-links-line');
        }

        foreach ($this->peerEvents($this->transfers()) as $row) {
            $add($row->created_at, __('devices.timeline_transfer'), 'ri-file-transfer-line');
        }

        $alarms = $this->recent($this->deviceAlarms())->get(['created_at', 'typ', 'rustdesk_id']);
        foreach ($alarms->whereStrict('rustdesk_id', $id) as $alarm) {
            $add($alarm->created_at, $alarm->typeLabel(), 'ri-alarm-warning-line');
        }

        $notices = $this->notifications(timeline: true)->whereIn('event', [...self::DEVICE_NOTICES, 'security.alarm']);
        foreach ($this->recent($notices)->get(['created_at', 'event', 'subject']) as $notice) {
            $allowed = match (true) {
                $notice->subject === 'device:'.$id => self::DEVICE_NOTICES,
                preg_match('/^alarm:[0-9]+$/D', $notice->subject) === 1 => ['security.alarm'],
                default => [],
            };
            if (in_array($notice->event, $allowed, true)) {
                $add($notice->created_at, __('devices.timeline_notice', ['event' => AppriseNotifications::eventLabel($notice->event)]), 'ri-notification-3-line');
            }
        }
    }

    /** A reused RustDesk ID must not pull an earlier device's history into this one. */
    private function recent(Builder $query, bool $deviceHistory = true): Builder
    {
        if ($deviceHistory) {
            $this->sinceRegistration($query);
        }

        return $query->whereNotNull('created_at')->latest()->orderByDesc('id')->limit(self::LIMIT);
    }

    private function sinceRegistration(Builder $query): Builder
    {
        return $query->when($this->device->created_at, fn (Builder $q, Carbon $since) => $q->where('created_at', '>=', $since));
    }
}
