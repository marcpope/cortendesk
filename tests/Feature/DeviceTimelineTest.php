<?php

use App\Livewire\AgentDetail;
use App\Livewire\DeviceDetail;
use App\Models\Agent;
use App\Models\AgentCommand;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
use App\Models\AuditFileTransfer;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\NotificationDelivery;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\Monitoring;
use App\Support\RustDeskReleases;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    $this->role = Role::create(['name' => 'Timeline', 'permissions' => ['device' => 'r']]);
    $this->viewer = User::factory()->create(['role_id' => $this->role->id]);
    $this->device = Device::create([
        'rustdesk_id' => '12003456', 'uuid' => 'timeline-machine', 'user_id' => $this->viewer->id,
        'username' => 'private-user', 'last_online_ip' => '192.0.2.51',
    ]);
    $this->device->forceFill(['created_at' => '2026-01-01 12:00:00'])->save();
});

it('shows only recorded device timestamps to a device reader and refreshes them', function () {
    $page = Livewire::actingAs($this->viewer)->test(DeviceDetail::class, ['deviceId' => $this->device->id])
        ->assertSee('Timeline')->assertDontSee('Device record created')
        ->call('setTab', 'timeline')->assertSet('tab', 'timeline')
        ->assertSeeInOrder(['Device record created', '2026-01-01 12:00:00'])
        ->assertDontSee('private-user')->assertDontSee('192.0.2.51');

    $this->device->update(['last_online_at' => '2026-01-02 13:00:00']);
    $page->call('$refresh')->assertSeeInOrder(['Last seen', '2026-01-02 13:00:00', 'Device record created']);

    $this->device->forceFill(['created_at' => null, 'last_online_at' => null])->save();
    $page->call('$refresh')->assertSee('No recorded events to show.')->assertDontSee('Device record created');
});

it('merges scoped operational records by timestamp without private log fields', function () {
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'r']]);
    $id = $this->device->rustdesk_id;
    $target = Device::create(['rustdesk_id' => '4444', 'uuid' => 'target', 'user_id' => $this->viewer->id]);
    $private = ['from_name' => 'private-peer', 'ip' => '192.0.2.52', 'note' => 'private-note'];
    AuditConnection::forceCreate(['rustdesk_id' => $id, 'from_peer' => '3333', 'created_at' => '2026-01-02 10:00:00'] + $private);
    AuditConnection::forceCreate(['rustdesk_id' => $id, 'action' => 'new', 'created_at' => '2026-01-02 11:00:00'] + $private);
    AuditConnection::forceCreate(['rustdesk_id' => '4444', 'from_peer' => $id, 'created_at' => '2026-01-02 12:00:00'] + $private);
    AuditConnection::forceCreate(['rustdesk_id' => '5555', 'from_peer' => $id, 'created_at' => '2026-01-02 12:01:00'] + $private);
    AuditFileTransfer::forceCreate(['rustdesk_id' => $id, 'path' => 'private-path', 'created_at' => '2026-01-02 13:00:00']);
    $alarm = AlarmLog::forceCreate(['rustdesk_id' => $id, 'typ' => 2, 'info' => 'private-alarm', 'created_at' => '2026-01-02 14:00:00']);
    $other = AlarmLog::create(['rustdesk_id' => '5555', 'typ' => 10]);
    $notice = ['status' => 'failed', 'title' => 'private-title', 'error' => 'private-error', 'body' => 'private-body'];
    NotificationDelivery::forceCreate(['subject' => 'alarm:'.$alarm->id, 'event' => 'security.alarm', 'created_at' => '2026-01-02 15:00:00'] + $notice);
    NotificationDelivery::forceCreate(['subject' => 'device:'.$id, 'event' => 'device.offline', 'created_at' => '2026-01-02 16:00:00'] + $notice);
    NotificationDelivery::create(['subject' => 'alarm:'.$other->id, 'event' => 'security.alarm'] + $notice);
    NotificationDelivery::create(['subject' => 'device:'.$id, 'event' => 'private-event'] + $notice);

    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertOk()
        ->assertSeeInOrder(['Notification recorded: Device offline', 'Notification recorded: Security alarm',
            'Rapid access attempts', 'File transfer recorded', 'Outgoing connection recorded',
            'Connection attempt recorded', 'Incoming connection recorded', 'Device record created'])
        ->assertDontSee('private-')->assertDontSee('192.0.2.52')->assertDontSee('12:01:00')
        ->assertDontSee('ID whitelist block')->assertViewHas('timeline', fn ($rows) => $rows->count() === 8);

    $target->update(['user_id' => null]);
    $page->call('$refresh')->assertOk()->assertDontSee('Outgoing connection recorded');
    $this->role->update(['permissions' => ['device' => 'r']]);
    $page->call('$refresh')->assertOk()->assertViewHas('timeline', fn ($rows) => $rows->count() === 1);
});

it('rechecks device permission and fleet membership on an open timeline', function () {
    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertSee('Device record created');
    $this->device->update(['user_id' => null]);
    $page->call('$refresh')->assertNotFound();

    $this->device->update(['user_id' => $this->viewer->id]);
    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertSee('Device record created');
    $this->role->update(['permissions' => ['audit' => 'rw']]);
    $page->call('$refresh')->assertForbidden();
});

it('limits console events to exact device and current agent targets and rechecks both grants', function () {
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'rw', 'monitoring' => 'r']]);
    $agent = Agent::create([
        'device_id' => $this->device->id, 'machine_uuid' => 'timeline-agent', 'public_id' => 'private-id',
        'secret_hash' => 'private-secret', 'last_ip' => '192.0.2.53', 'latest' => ['output' => 'private-output'],
        'inventory_at' => '2026-01-03 09:00:00', 'last_seen_at' => '2026-01-03 10:00:00',
    ]);
    $id = $this->device->rustdesk_id;
    $log = function (string $action, string $type, string $target, string $at = '2026-01-04 09:00:00') use ($id) {
        ConsoleAudit::forceCreate([
            'action' => $action, 'target_type' => $type, 'target_id' => $target, 'created_at' => $at,
            'username' => 'private-operator', 'ip' => '192.0.2.54', 'summary' => 'private-token '.$id,
        ]);
    };
    $log('device.update', 'device', $id, '2026-01-03 11:00:00');
    $log('agent.enroll', 'agent', (string) $agent->id, '2026-01-03 08:00:00');
    $log('agent.re-enroll', 'agent', (string) $agent->id, '2026-01-03 08:30:00');
    $log('agent.issue-ack', 'agent', (string) $agent->id, '2026-01-03 10:30:00');
    $log('device.approve', 'device', $id, '2025-12-31 18:00:00'); // Previous use of this ID.
    $log('device.disable', 'device', $id.'0');
    $log('device.enable', 'user', $id);
    $log('device.initiate', 'device', '');
    $log('device.private-action', 'device', $id);
    $log('agent.disable', 'agent', $agent->id.'0');
    $log('agent.command-result', 'agent', (string) $agent->id);
    $log('agent.token-create', 'agent', (string) $agent->id);

    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertOk()
        ->assertSeeInOrder(['Device updated', 'Issue acknowledged', 'Last report', 'Inventory received',
            'Agent re-enrolled', 'Agent enrolled', 'Device record created'])
        ->assertDontSee('private-')->assertDontSee('192.0.2.')->assertDontSee('installed')
        ->assertViewHas('timeline', fn ($rows) => $rows->count() === 7);

    Setting::put(Monitoring::SETTING_ENABLED, '0');
    $page->call('$refresh')->assertOk()->assertSee('Device updated')->assertViewHas('timeline', fn ($rows) => $rows->count() === 2);
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'rw']]);
    $page->call('$refresh')->assertOk()->assertSee('Device updated')->assertViewHas('timeline', fn ($rows) => $rows->count() === 2);
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'r', 'monitoring' => 'r']]);
    $page->call('$refresh')->assertOk()->assertSee('Last report')->assertViewHas('timeline', fn ($rows) => $rows->count() === 3);

    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'rw', 'monitoring' => 'r']]);
    $page->call('$refresh')->assertSee('Agent enrolled');
    $agent->update(['device_id' => null, 'rustdesk_id' => $id]);
    $page->call('$refresh')->assertOk()->assertViewHas('timeline', fn ($rows) => $rows->count() === 2);
});

it('keeps the newest twenty visible events with deterministic ties across sources and polls', function () {
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'rw']]);
    $id = $this->device->rustdesk_id;
    foreach (range(1, 25) as $second) {
        AuditConnection::forceCreate(['rustdesk_id' => $id, 'created_at' => sprintf('2026-01-02 14:00:%02d', $second)]);
    }
    foreach (['device.update', 'device.assign'] as $action) {
        ConsoleAudit::forceCreate(['action' => $action, 'target_type' => 'device', 'target_id' => $id,
            'summary' => 'private-change', 'created_at' => '2026-01-02 14:00:24']);
    }
    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertOk();
    foreach ([false, true] as $refresh) {
        if ($refresh) {
            $page->call('$refresh')->assertOk();
        }
        $page->assertViewHas('timeline', fn ($rows) => $rows->count() === 20)
            ->assertSeeInOrder(['14:00:25', '14:00:24', 'Device assigned', 'Device updated', '14:00:23', '14:00:08'])
            ->assertDontSee('14:00:07')->assertDontSee('Device record created');
    }
});

it('loads monitoring directives before a poll can enable the device tab', function () {
    Setting::put(Monitoring::SETTING_ENABLED, '0');
    $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'rw']]);
    Agent::create([
        'device_id' => $this->device->id, 'machine_uuid' => 'late-agent', 'public_id' => 'late-agent',
        'secret_hash' => 'unused', 'watch_services' => ['late-watch'],
    ]);

    $this->actingAs($this->viewer)->get(route('devices.show', $this->device->id))->assertOk()
        ->assertDontSee('late-watch')->assertDontSee('wire:agent-charts', false)
        ->assertSeeInOrder(['assets/vendor/apexcharts/apexcharts.min.js', 'assets/js/monitoring.js'], false);
    $page = Livewire::test(DeviceDetail::class, ['deviceId' => $this->device->id]);
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    $page->call('$refresh')->assertSee('late-watch')->assertSeeHtml('wire:agent-charts')->assertSeeHtml('wire:confirm-monitoring=');
});

it('remounts agent charts after leaving the timeline only while monitoring is allowed', function () {
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'rw']]);
    Agent::create([
        'device_id' => $this->device->id, 'machine_uuid' => 'chart-agent', 'public_id' => 'chart-agent',
        'secret_hash' => 'unused', 'watch_services' => ['private-watch'], 'last_seen_at' => now(),
    ]);

    $page = Livewire::actingAs($this->viewer)->test(DeviceDetail::class, ['deviceId' => $this->device->id])
        ->assertSee('private-watch')->assertSeeHtml('wire:confirm-monitoring=')
        ->call('setTab', 'timeline')->assertSee('Last report')
        ->assertDontSee('private-watch')->assertDontSeeHtml('data-series=')->assertDontSeeHtml('agent-series')
        ->assertDontSeeHtml('data-monitoring-default')->assertDontSeeHtml('data-monitoring-hidden-draft')
        ->call('setTab', 'overview')->assertSee('private-watch')->assertSeeHtml('wire:agent-charts')
        ->call('setTab', 'monitoring')->assertSet('tab', 'monitoring')
        ->call('setTab', 'timeline')->assertDontSeeHtml('wire:agent-charts');

    $this->role->update(['permissions' => ['device' => 'r']]);
    $page->call('$refresh')->assertDontSee('Last report')
        ->call('setTab', 'monitoring')->assertSet('tab', 'overview')
        ->assertDontSee('private-watch')->assertDontSeeHtml('wire:agent-charts')->assertDontSeeHtml('wire:confirm-monitoring=');
});

it('keeps action defaults distinct from draft values after a monitoring poll', function () {
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    Cache::put(RustDeskReleases::CACHE_KEY, ['9.8.1' => [], '9.8.0' => []]);
    $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'r', 'agent_command' => 'rw']]);
    $agent = Agent::forceCreate([
        'device_id' => $this->device->id, 'machine_uuid' => 'draft-agent', 'public_id' => 'draft-agent',
        'secret_hash' => 'unused', 'enabled' => true, 'capabilities' => AgentCommand::ACTIONS,
    ]);

    Livewire::actingAs($this->viewer)->test(AgentDetail::class, ['agentId' => $agent->id, 'embedded' => true])
        ->call('openAction', 'reboot')->set('rebootDelay', 300)->set('rebootMessage', 'draft')->call('$refresh')
        ->assertSet('rebootDelay', 300)->assertSet('rebootMessage', 'draft')
        ->assertSeeHtml('data-monitoring-default="0"')->assertSeeHtml('data-monitoring-default=""')
        ->call('openAction', 'os.update')->set('updateReboot', true)->call('$refresh')
        ->assertSet('updateReboot', true)->assertSeeHtml('data-monitoring-default="false"')
        ->call('openAction', 'rustdesk.upgrade')->set('rustdeskVersion', '9.8.0')->call('$refresh')
        ->assertSet('rustdeskVersion', '9.8.0')->assertSeeHtml('data-monitoring-default="9.8.1"')
        ->call('closeAction')->assertDontSeeHtml('data-monitoring-default');
    expect($agent->commands()->count())->toBe(0);
});

it('flags only recoverable action drafts whose fields are no longer rendered', function (
    string $action, string $field, mixed $value, mixed $default, string $other,
) {
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    Cache::put(RustDeskReleases::CACHE_KEY, ['9.8.1' => [], '9.8.0' => []]);
    $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'r', 'agent_command' => 'rw']]);
    $agent = Agent::forceCreate([
        'device_id' => $this->device->id, 'machine_uuid' => 'hidden-agent', 'public_id' => 'hidden-agent',
        'secret_hash' => 'unused', 'enabled' => true, 'capabilities' => AgentCommand::ACTIONS,
    ]);

    Livewire::actingAs($this->viewer)->test(AgentDetail::class, ['agentId' => $agent->id, 'embedded' => true])
        ->call('openAction', $action)->assertSet($field, $default)
        ->set($field, $value)->call('$refresh')->assertDontSeeHtml('data-monitoring-hidden-draft')
        ->call('openAction', $other)->call('$refresh')->assertDontSeeHtml('id="'.$field.'"')
        ->assertSet($field, $value)->assertSeeHtml('data-monitoring-hidden-draft')
        ->call('openAction', $action)->assertSet($field, $value)->assertDontSeeHtml('data-monitoring-hidden-draft')
        ->set($field, $default)->call('openAction', $other)->assertDontSeeHtml('data-monitoring-hidden-draft');

    expect($agent->commands()->count())->toBe(0);
})->with([
    'message' => ['reboot', 'rebootMessage', 'private draft', '', 'os.update'],
    'delay' => ['reboot', 'rebootDelay', 300, 0, 'os.update'],
    'update' => ['os.update', 'updateReboot', true, false, 'reboot'],
    'version' => ['rustdesk.upgrade', 'rustdeskVersion', '9.8.0', '9.8.1', 'os.update'],
]);

describe('monitoring action drafts', function () {
    beforeEach(function () {
        Setting::put(Monitoring::SETTING_ENABLED, '1');
        Setting::put(Monitoring::SETTING_COMMANDS, '1');
        Cache::put(RustDeskReleases::CACHE_KEY, [
            '9.8.1' => [], '9.8.0' => ['rustdesk-9.8.0-x86_64.exe' => str_repeat('a', 64)],
        ]);
        $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'r', 'agent_command' => 'rw']]);
        $this->agent = Agent::forceCreate([
            'device_id' => $this->device->id, 'machine_uuid' => 'form-agent', 'public_id' => 'form-agent',
            'secret_hash' => 'unused', 'enabled' => true, 'capabilities' => AgentCommand::ACTIONS,
            'os' => 'windows', 'arch' => 'amd64',
        ]);

        $this->page = Livewire::actingAs($this->viewer)->test(AgentDetail::class, ['agentId' => $this->agent->id, 'embedded' => true]);
    });

    it('cancels only the active action draft while close keeps it recoverable', function () {
        $this->page->call('openAction', 'rustdesk.upgrade')->assertSet('rustdeskVersion', '9.8.1')
            ->set('rustdeskVersion', '9.8.0')->call('$refresh')
            ->assertSeeHtml('wire:click="cancelAction"')->call('cancelAction')
            ->assertSet('action', '')->assertDontSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', 'rustdesk.upgrade')->assertSet('rustdeskVersion', '9.8.1')
            ->call('openAction', 'reboot')->set('rebootDelay', 900)->set('rebootMessage', 'keep me')
            ->call('closeAction')->assertSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', 'os.update')->set('updateReboot', true)
            ->call('openAction', 'rustdesk.upgrade')->set('rustdeskVersion', '9.8.0')->call('cancelAction')
            ->assertSeeHtml('data-monitoring-hidden-draft')->assertSet('updateReboot', true)
            ->call('openAction', 'os.update')->call('cancelAction')->assertSet('updateReboot', false)
            ->assertSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', 'reboot')->assertSet('rebootDelay', 900)->assertSet('rebootMessage', 'keep me')
            ->call('cancelAction')->assertSet('rebootDelay', 0)->assertSet('rebootMessage', '')
            ->assertDontSeeHtml('data-monitoring-hidden-draft');

        expect($this->agent->commands()->count())->toBe(0);
    });

    it('clears only submitted fields after a successful action', function () {
        $this->page->call('openAction', 'reboot')->set('rebootDelay', 300)->set('rebootMessage', 'keep me')
            ->call('openAction', 'os.update')->set('updateReboot', true)->call('queueAction')
            ->assertHasNoErrors()->assertSet('notice.tone', 'success')->assertSet('action', '')
            ->assertSet('rebootMessage', 'keep me')->assertSet('updateReboot', false)
            ->assertSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', 'reboot')->assertSet('rebootDelay', 300)->call('queueAction')
            ->assertHasNoErrors()->assertSet('rebootDelay', 0)->assertSet('rebootMessage', '')
            ->assertDontSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', 'rustdesk.upgrade')->set('rustdeskVersion', '9.8.0')->call('queueAction')
            ->assertHasNoErrors()->assertSet('action', '')->assertDontSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', 'rustdesk.upgrade')->assertSet('rustdeskVersion', '9.8.1');

        $params = $this->agent->commands()->get()->keyBy('type');
        expect($params)->toHaveCount(3)
            ->and($params['os.update']->params)->toBe(['reboot' => true])
            ->and($params['reboot']->params)->toBe(['delay' => 300, 'message' => 'keep me'])
            ->and($params['rustdesk.upgrade']->params['version'])->toBe('9.8.0');
    });

    it('keeps unapplied draft values when a command of the same type is open', function (
        string $action, array $original, array $draft,
    ) {
        $this->page->call('openAction', $action)->set($original)->call('queueAction')
            ->assertSet('notice.tone', 'success')->assertDontSeeHtml('data-monitoring-hidden-draft');
        $queued = $this->agent->commands()->sole();

        $this->page->call('openAction', $action)->set($draft)->call('queueAction')
            ->assertHasNoErrors()->assertSet('notice.tone', 'info')->assertSet('action', '');

        $existing = $this->agent->commands()->sole();
        expect($existing->id)->toBe($queued->id)
            ->and($existing->params)->toBe($queued->params)
            ->and(ConsoleAudit::where('action', 'agent.command')->count())->toBe(1);

        $this->page->call('$refresh')->assertSeeHtml('data-monitoring-hidden-draft')
            ->call('openAction', $action)->assertDontSeeHtml('data-monitoring-hidden-draft');
        foreach ($draft as $field => $value) {
            $this->page->assertSetStrict($field, $value);
        }
        $this->page->call('cancelAction')->assertDontSeeHtml('data-monitoring-hidden-draft');
    })->with([
        'reboot' => ['reboot', ['rebootDelay' => 300, 'rebootMessage' => 'queued'], ['rebootDelay' => 900, 'rebootMessage' => 'later']],
        'OS update' => ['os.update', ['updateReboot' => false], ['updateReboot' => true]],
    ]);

    it('keeps the draft on a rejected action', function () {
        Setting::put(Monitoring::SETTING_COMMANDS, '0');
        $this->page->call('openAction', 'reboot')->set('rebootDelay', 300)->set('rebootMessage', 'retry')
            ->call('queueAction')->assertHasErrors('action')->assertSet('action', 'reboot')
            ->assertSet('rebootMessage', 'retry')->assertSet('rebootDelay', 300);
        expect($this->agent->commands()->count())->toBe(0);
    });
});

it('drops an open watch draft when monitoring permissions are withdrawn', function () {
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'rw']]);
    $agent = Agent::create([
        'device_id' => $this->device->id, 'machine_uuid' => 'editor-agent', 'public_id' => 'editor-agent',
        'secret_hash' => 'unused', 'watch_services' => ['saved-watch'],
    ]);

    $editor = Livewire::actingAs($this->viewer)->test(AgentDetail::class, ['agentId' => $agent->id, 'embedded' => true])
        ->call('editWatch')->set('watchInput', 'private-draft')->call('$refresh')
        ->assertSet('editingWatch', true)->assertSet('watchInput', 'private-draft')
        ->assertSeeHtml('data-monitoring-default="saved-watch"');

    $this->role->update(['permissions' => ['device' => 'r', 'monitoring' => 'r']]);
    $editor->call('$refresh')->assertOk()->assertSet('editingWatch', false)->assertSet('watchInput', '')
        ->assertDontSeeHtml('id="watchInput"')->assertSee('saved-watch');
    $this->role->update(['permissions' => ['device' => 'r']]);
    $editor->call('$refresh')->assertForbidden();
    expect($agent->fresh()->watch_services)->toBe(['saved-watch']);
});

it('does not preload private notes or share history on a direct timeline visit', function () {
    config(['cortendesk.share_links' => true]);
    $this->device->update(['note' => 'private-device-note']);
    Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])
        ->assertOk()->assertSee('Device record created')->assertDontSee('private-device-note')->assertSet('note', '')
        ->assertDontSee('device-shares')
        ->call('setTab', 'details')->assertOk()->assertSee('private-device-note')->assertSee('device-shares');
});

it('drops cached administrator access on poll and denies a disabled account', function () {
    $this->viewer->update(['is_admin' => true]);
    ConsoleAudit::system('device.update', 'private-audit', 'device', $this->device->rustdesk_id);
    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertSee('Device updated');
    User::whereKey($this->viewer->id)->update(['is_admin' => false]);
    $page->call('$refresh')->assertOk()->assertDontSee('Device updated');
    User::whereKey($this->viewer->id)->update(['is_active' => false]);
    $page->call('$refresh')->assertForbidden();
});

it('stops showing the timeline after device deletion or quarantine', function (string $change) {
    config(['cortendesk.share_links' => false]);
    $page = Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertSee('Device record created');
    if ($change === 'delete') {
        $this->device->delete();
    } else {
        $this->device->update(['status' => Device::STATUS_PENDING]);
    }
    $page->call('$refresh')->assertNotFound();
})->with(['delete', 'quarantine']);

it('shows an agent enrollment before device registration only as history of the current agent', function () {
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'rw', 'monitoring' => 'r']]);
    $agent = Agent::forceCreate([
        'device_id' => $this->device->id, 'machine_uuid' => 'earlier-agent', 'public_id' => 'earlier',
        'secret_hash' => 'unused', 'created_at' => '2025-12-30 10:00:00',
    ]);
    ConsoleAudit::forceCreate([
        'action' => 'agent.enroll', 'target_type' => 'agent', 'target_id' => (string) $agent->id,
        'created_at' => '2025-12-30 10:00:01', 'summary' => 'private-enrollment',
    ]);
    Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertOk()
        ->assertSeeInOrder(['Device record created', 'Currently linked agent: Agent enrolled', '2025-12-30 10:00:01'])
        ->assertDontSee('2025-12-30 10:00:00')->assertDontSee('private-enrollment');
});

it('does not attribute mismatched references or console security notices to a device', function () {
    $this->role->update(['permissions' => ['device' => 'r', 'audit' => 'rw']]);
    $id = $this->device->rustdesk_id;
    $alarm = AlarmLog::create(['rustdesk_id' => $id, 'typ' => AlarmLog::TYP_BRUTE_FORCE]);
    NotificationDelivery::create(['event' => 'security.alarm', 'subject' => 'alarm:'.$alarm->id, 'status' => 'sent', 'title' => 'private']);
    AuditConnection::create(['rustdesk_id' => $id.' ', 'from_peer' => '888']);
    AuditFileTransfer::create(['rustdesk_id' => $id.' ']);
    AlarmLog::create(['rustdesk_id' => $id.' ', 'typ' => 1]);
    Livewire::actingAs($this->viewer)->withQueryParams(['tab' => 'timeline'])
        ->test(DeviceDetail::class, ['deviceId' => $this->device->id])->assertOk()
        ->assertViewHas('timeline', fn ($rows) => $rows->count() === 1);
});
