<?php

use App\Http\Controllers\Agent\AgentApiController;
use App\Livewire\AgentDetail;
use App\Livewire\MonitoringDashboard;
use App\Models\Agent;
use App\Models\AgentCommand;
use App\Models\AgentEnrollmentToken;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\AgentCommands;
use App\Services\AgentReports;
use App\Services\FleetCompliance;
use App\Support\MaintenanceWindow;
use App\Support\Monitoring;
use App\Support\MonitoringEvidence;
use App\Support\RustDeskReleases;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    Notification::fake();
    Queue::fake();
    Setting::put(Monitoring::SETTING_ENABLED, '1');
    config(['cortendesk.agent_manifest' => base_path('tests/Fixtures/agent-manifest-unpublished.json')]);
    $this->freezeTime();
});

afterEach(function () {
    Http::assertNothingSent();
    Notification::assertNothingSent();
    Queue::assertNothingPushed();
});

function policyMachine(string $name, array $latest, array $attributes = []): Agent
{
    $agent = new Agent($attributes + [
        'hostname' => $name,
        'public_id' => (string) Str::ulid(),
        'machine_uuid' => (string) Str::uuid(),
        'enabled' => true,
        'last_seen_at' => now(),
        'latest' => $latest,
    ]);
    $agent->rotateSecret();
    $agent->save();

    return $agent;
}

it('applies inclusive per-resource thresholds to live attention labels, counts and filters', function () {
    config(['monitoring_policy.thresholds' => ['cpu' => '70', 'memory' => 80, 'disk' => 85]]);
    $report = [
        'cpu' => ['percent' => 70],
        'memory' => ['used' => 8, 'total' => 10],
        'disks' => [['mount' => '/', 'used' => 1, 'total' => 100], ['mount' => '/data', 'used' => 85, 'total' => 100]],
    ];
    policyMachine('boundary', $report);
    policyMachine('disabled-node', $report, ['enabled' => false]);
    policyMachine('stale-node', $report, ['last_seen_at' => now()->subDay()]);
    policyMachine('no-data', []);
    policyMachine('under-limit', ['cpu' => ['percent' => 69.9]]);

    Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class)
        ->assertViewHas('attentionCount', 1)
        ->assertSee('CPU at 70%')->assertSee('Memory at 80%')->assertSee('Disk /data at 85%')
        ->call('showMachines', 'attention')->assertSee('boundary')
        ->assertDontSee('disabled-node')->assertDontSee('stale-node')->assertDontSee('no-data')->assertDontSee('under-limit')
        ->assertSee('CPU ≥ 70%, memory ≥ 80%, disk ≥ 85%');
    $this->assertDatabaseCount('agent_commands', 0);
});

it('keeps invalid thresholds at 90 and does not erase independent low-space warnings', function () {
    foreach ([null, '', 0, -1, '101', true, '70.5', '1e2', []] as $bad) {
        config(['monitoring_policy.thresholds.cpu' => $bad]);
        expect(Monitoring::threshold('cpu'))->toBe(90);
    }
    config(['monitoring_policy.thresholds' => ['cpu' => 100, 'disk' => 100]]);
    $agent = policyMachine('limit', ['cpu' => ['percent' => 99]]);
    expect(MonitoringDashboard::needsAttention($agent))->toBeFalse();
    $agent->latest = ['disks' => [['mount' => '/', 'used' => 95, 'total' => 100]]];
    expect(MonitoringDashboard::needsAttention($agent))->toBeTrue();
});

function policyReport(string $version = '1.2.3'): array
{
    return [
        'agent_version' => $version,
        'rustdesk' => ['installed' => true, 'version' => '1.10.0', 'running' => true],
        'reboot_pending' => false,
        'health' => [
            'collected_at' => now()->timestamp,
            'firewall' => true,
            'updates' => ['missing' => 0, 'failed' => 0],
        ],
    ];
}

it('shows a scoped opt-in compliance matrix including unknowns and rechecks visibility', function () {
    $group = DeviceGroup::create(['name' => 'Visible']);
    $viewer = User::factory()->create();
    $viewer->deviceGroups()->attach($group);
    $attrs = ['device_group_id' => $group->id, 'agent_version' => '1.2.3'];
    $a = policyMachine('in-policy', policyReport(), $attrs);
    policyMachine('old-version', policyReport('1.2.2'), ['agent_version' => '1.2.2'] + $attrs);
    policyMachine('no-report', [], ['last_seen_at' => null] + $attrs);
    policyMachine('not-visible', policyReport());

    $dashboard = Livewire::actingAs($viewer)->test(MonitoringDashboard::class)
        ->assertDontSee('Fleet health compliance');
    config(['monitoring_policy.compliance' => true, 'monitoring_policy.min_agent' => '1.2.3', 'monitoring_policy.min_rustdesk' => '1.9.0']);
    $dashboard->call('setTab', 'compliance')->assertSet('tab', 'compliance')
        ->assertSee('Fleet health compliance')->assertSee('Agent ≥ 1.2.3')->assertSee('RustDesk ≥ 1.9.0')
        ->assertSee('in-policy')->assertSee('old-version')->assertSee('no-report')->assertDontSee('not-visible')
        ->assertSee('Unknown')->assertSee(route('monitoring.agent', $a->id), false)
        ->assertViewHas('compliance', fn ($report) => $report['counts'] === ['ok' => 1, 'failed' => 1, 'unknown' => 1]);

    $a->update(['device_group_id' => null]);
    $dashboard->call('$refresh')->assertDontSee('in-policy')
        ->assertViewHas('compliance', fn ($report) => $report['counts']['ok'] === 0);
    config(['monitoring_policy.compliance' => false]);
    $dashboard->set('tab', 'compliance')->assertDontSee('Fleet health compliance')->assertViewHas('compliance', null);
    $this->assertDatabaseCount('agent_commands', 0);
});

it('distinguishes incomplete evidence from failures even when an issue was acknowledged', function () {
    config(['monitoring_policy.min_agent' => '1.2.3', 'monitoring_policy.min_rustdesk' => '1.9.0']);
    $agent = policyMachine('fixture', policyReport(), ['agent_version' => '1.2.3']);
    $agent->acknowledged_issues = ['firewall_off' => true];
    $row = fn () => (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id];
    $ok = ['agent' => 'ok', 'rustdesk' => 'ok', 'updates' => 'ok', 'health' => 'ok'];
    expect($row()['checks'])->toBe($ok);
    foreach ([
        [['updates' => ['missing' => 0]], 'updates', 'unknown'],
        [['updates' => ['failed' => 2]], 'updates', 'failed'],
        [['updates' => ['missing' => 1, 'failed' => 0]], 'updates', 'failed'],
        [['updates' => ['missing' => -1, 'failed' => 0]], 'updates', 'unknown'],
        [['firewall' => false], 'health', 'failed'],
        [['smart' => [['healthy' => false]]], 'health', 'failed'],
        [['services' => [['state' => 'stopped']]], 'health', 'failed'],
        [['antivirus' => [['enabled' => true]]], 'health', 'unknown'],
        [['encryption' => [['encrypted' => false]]], 'health', 'failed'],
    ] as [$change, $key, $expected]) {
        $report = policyReport();
        $report['health'] = $change + $report['health'];
        $agent->latest = $report;
        expect($row()['checks'])->toBe(array_replace($ok, [$key => $expected]));
    }
    $agent->latest = ['reboot_pending' => true] + policyReport();
    expect($row()['checks']['updates'])->toBe('failed');
    $agent->latest = ['rustdesk' => ['installed' => false, 'version' => '1.10.0']] + policyReport();
    expect($row()['checks']['rustdesk'])->toBe('unknown');
    $agent->latest = policyReport('1.2.3-beta');
    expect($row()['checks']['agent'])->toBe('unknown');
    $agent->latest = policyReport('1.2.1');
    expect($row()['state'])->toBe('failed');
    config(['monitoring_policy.min_agent' => 'invalid']);
    expect($row()['state'])->toBe('unknown');
});

it('does not count stale or undated slow checks or offline and disabled agents as passing', function () {
    config(['monitoring_policy.min_agent' => '1.2.3']);
    $agent = policyMachine('age', policyReport(), ['agent_version' => '1.2.3']);
    $row = fn () => (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id];
    foreach ([null, now()->subDays(2)->timestamp, now()->addDay()->timestamp] as $time) {
        $report = policyReport();
        $report['health']['collected_at'] = $time;
        $agent->latest = $report;
        expect($row()['checks'])->toBe(['agent' => 'ok', 'updates' => 'unknown', 'health' => 'unknown']);
    }
    $agent->latest = policyReport();
    $agent->enabled = false;
    expect(array_unique($row()['checks']))->toBe(['agent' => 'unknown']);
    $agent->enabled = true;
    $agent->last_seen_at = now()->subSeconds(Monitoring::onlineWindow() + 1);
    expect($row()['state'])->toBe('unknown');
    $agent->last_seen_at = now();
    config(['monitoring_policy.min_agent' => null]);
    expect($row()['checks']['version'])->toBe('unknown')->and($row()['state'])->toBe('unknown');
});

it('denies polling after monitoring read access is revoked', function (string $component) {
    config(['monitoring_policy.compliance' => true]);
    $role = Role::create(['name' => 'Watcher', 'permissions' => Role::normalizePermissions(['monitoring' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    $group = DeviceGroup::create(['name' => 'Visible']);
    $viewer->deviceGroups()->attach($group);
    $agent = policyMachine('visible-before-revocation', policyReport(), ['device_group_id' => $group->id]);
    $params = $component === AgentDetail::class ? ['agentId' => $agent->id] : ['tab' => 'compliance'];
    $page = Livewire::actingAs($viewer)->test($component, $params)->assertSee($agent->hostname);

    $role->update(['permissions' => Role::normalizePermissions(['device' => 'r'])]);
    Livewire::actingAs($viewer->fresh());
    $page->call('$refresh')->assertForbidden();
})->with(['dashboard' => [MonitoringDashboard::class], 'detail' => [AgentDetail::class]]);

it('only credits an agent version present in the current report on refresh', function () {
    config(['monitoring_policy.compliance' => true, 'monitoring_policy.min_agent' => '1.2.3']);
    $agent = policyMachine('current-version', []);
    $reports = app(AgentReports::class);
    $reports->report($agent, policyReport(), null);
    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test(MonitoringDashboard::class, ['tab' => 'compliance'])
        ->assertViewHas('compliance', fn ($report) => $report['rows'][$agent->id]['state'] === 'ok');

    $input = policyReport();
    unset($input['agent_version']);
    $reports->report($agent, $input, null);
    expect($agent->refresh()->agent_version)->toBe('1.2.3');
    $page->call('$refresh')
        ->assertViewHas('compliance', fn ($report) => $report['rows'][$agent->id]['checks']['agent'] === 'unknown');
});

it('withholds credit for a legacy snapshot until strict ingestion even with no version supplied', function () {
    config(['monitoring_policy.min_rustdesk' => '1.9.0']);
    $legacy = policyReport();
    unset($legacy['agent_version']);
    $legacy['health']['smart'] = [['healthy' => true]];
    $agent = policyMachine('legacy-snapshot', $legacy, ['agent_version' => '1.2.3']);
    $checks = fn () => (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks'];
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $detail = Livewire::test(AgentDetail::class, ['agentId' => $agent->id]);
    $overview = $page->viewData('overview');
    expect($checks())->toBe(['rustdesk' => 'unknown', 'updates' => 'unknown', 'health' => 'unknown'])
        ->and($overview['updatesClear'])->toBeFalse()
        ->and($overview['states']['healthy'])->toBe(0)
        ->and($overview['security']['firewall'])->toBe(['ok' => 0, 'of' => 0])
        ->and($overview['rustdeskVersions'])->toBeEmpty()
        ->and(MonitoringDashboard::rustdeskOutdated($agent, '2.0.0'))->toBeFalse();
    $detail->assertDontSee('Not needed')->assertDontSee('Service running')->assertDontSee('SMART healthy');
    $agent->latest = ['rustdesk' => ['installed' => true, 'running' => false]] + $legacy;
    expect($agent->issues())->toBe([]); // pre-upgrade false could be an omitted field

    app(AgentReports::class)->report($agent, $legacy, null);
    expect($agent->refresh()->latest)->toHaveKey('agent_version')
        ->and($agent->latest['agent_version'])->toBeNull()
        ->and($checks())->toBe(['rustdesk' => 'ok', 'updates' => 'ok', 'health' => 'ok']);
    $page->call('$refresh')->assertViewHas('overview', fn ($o) => $o['updatesClear'] && $o['states']['healthy'] === 1);
    $detail->call('$refresh')->assertSee('Not needed')->assertSee('Service running')->assertSee('SMART healthy');
});

it('retains explicit legacy failures without crediting ambiguous defaults', function () {
    $legacy = policyReport();
    unset($legacy['agent_version']);
    $legacy['health']['updates']['failed'] = 2;
    $legacy['health']['firewall'] = false;
    $agent = policyMachine('legacy-failure', $legacy);
    $checks = (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks'];
    expect($checks['updates'])->toBe('failed')->and($checks['health'])->toBe('failed')
        ->and(array_column($agent->issues(), 'key'))->toContain('updates_failed', 'firewall_off');
});

it('requires a fresh report after same-UUID re-enrollment without losing history', function () {
    config(['monitoring_policy.compliance' => true, 'monitoring_policy.min_rustdesk' => '1.9.0', 'monitoring_policy.min_agent' => '1.2.3']);
    [, $token] = AgentEnrollmentToken::issue('Fixture', null, null);
    $identity = ['machine_uuid' => (string) Str::uuid(), 'token' => $token, 'agent_version' => '1.2.3'];
    $enroll = function () use ($identity) {
        $response = $this->postJson('/agent/v1/enroll', $identity)->assertCreated();

        return ['Authorization' => 'Bearer '.$response->json('agent_id').'.'.$response->json('secret')];
    };
    $first = $enroll();
    $this->postJson('/agent/v1/report', policyReport(), $first)->assertOk()->assertJsonMissingPath('commands');
    $agent = Agent::sole();
    $sample = $agent->samples()->sole();
    $row = fn () => (new FleetCompliance)->report(collect([$agent->refresh()]))['rows'][$agent->id];
    expect($row()['state'])->toBe('ok');

    // Same token, version and frozen second: none can establish a new report.
    $second = $enroll();
    $unknown = ['agent' => 'unknown', 'rustdesk' => 'unknown', 'updates' => 'unknown', 'health' => 'unknown'];
    expect($row()['checks'])->toBe($unknown)
        ->and(Agent::sole()->id)->toBe($agent->id)
        ->and($agent->samples()->sole()->id)->toBe($sample->id);
    $this->postJson('/agent/v1/report', policyReport(), $first)->assertUnauthorized();
    $this->postJson('/agent/v1/report', ['trial' => true] + policyReport(), $second)->assertOk();
    $this->postJson('/agent/v1/inventory', ['hash' => str_repeat('a', 64)], $second)->assertOk();
    expect($row()['checks'])->toBe($unknown);

    $this->postJson('/agent/v1/report', policyReport(), $second)->assertOk()->assertJsonMissingPath('commands');
    expect($row()['state'])->toBe('ok')->and($agent->samples()->count())->toBe(2);
    $this->assertDatabaseCount('agent_commands', 0);
});

// Reproduce a request suspended just after middleware authentication. No network or sleeps.
function policyResumeReport(Agent $authenticated, array $input): \Illuminate\Http\JsonResponse
{
    $request = Request::create('/agent/v1/report', 'POST', $input);
    $request->attributes->set('agent', $authenticated);

    return app(AgentApiController::class)->report($request);
}

it('rejects an authenticated report overtaken by enrollment rotation', function () {
    [, $token] = AgentEnrollmentToken::issue('Fixture', null, null);
    $reports = app(AgentReports::class);
    $identity = ['machine_uuid' => (string) Str::uuid()];
    [$first, $secret] = $reports->enroll($token, $identity, null);
    $authenticated = Agent::fromBearer($first->public_id.'.'.$secret);
    $reports->report($authenticated, policyReport(), null);
    $sample = $first->samples()->sole();
    $outer = DB::transactionLevel();
    $rotationLocked = false;
    DB::listen(function ($query) use ($outer, &$rotationLocked) {
        if (str_contains($query->sql, 'from `agents` where `machine_uuid`')) {
            $rotationLocked = DB::transactionLevel() > $outer && str_contains($query->sql, 'for update');
        }
    });
    [$second] = $reports->enroll($token, $identity, null);
    expect($rotationLocked)->toBeTrue();
    $second->update(['watch_services' => ['fixture']]);
    $pending = $second->commands()->create([
        'public_id' => (string) Str::ulid(), 'type' => AgentCommand::AGENT_UPDATE, 'params' => [],
        'status' => AgentCommand::QUEUED, 'expires_at' => now()->addHour(),
    ]);

    $input = ['hostname' => 'stale-fixture', 'capabilities' => ['fixture']] + policyReport();
    $response = policyResumeReport($authenticated, $input);
    expect($response->getStatusCode())->toBe(401)
        ->and($response->getData(true))->toBe(['error' => 'revoked'])
        ->and(policyResumeReport($authenticated, ['trial' => true])->getStatusCode())->toBe(401)
        ->and($reports->report($authenticated, $input, null))->toBeNull()
        ->and($second->refresh()->latest)->toBeNull()
        ->and($second->last_seen_at)->toBeNull()
        ->and($second->hostname)->not->toBe('stale-fixture')
        ->and($second->supports('fixture'))->toBeFalse()
        ->and($second->samples()->sole()->id)->toBe($sample->id)
        ->and($pending->refresh()->status)->toBe(AgentCommand::QUEUED);

    $reports->report($second, policyReport('2.0.0'), null);
    expect(policyResumeReport($authenticated, $input)->getStatusCode())->toBe(401)
        ->and($second->refresh()->latest['agent_version'])->toBe('2.0.0')
        ->and($second->samples()->count())->toBe(2)
        ->and($pending->refresh()->sent_at)->toBeNull();
});

it('uses current settings under the enrollment lock and rolls back a failed dispatch', function () {
    $authenticated = policyMachine('current-settings', []);
    $agent = $authenticated->fresh();
    $agent->update(['enabled' => false]);
    $response = policyResumeReport($authenticated, policyReport());
    expect($response->getStatusCode())->toBe(403)
        ->and($response->getData(true))->toBe(['error' => 'disabled', 'interval' => Monitoring::DISABLED_INTERVAL])
        ->and($agent->samples()->count())->toBe(0);

    $agent->update(['enabled' => true, 'watch_services' => ['fixture']]);
    $pending = $agent->commands()->create([
        'public_id' => (string) Str::ulid(), 'type' => AgentCommand::AGENT_UPDATE, 'params' => [],
        'status' => AgentCommand::QUEUED, 'expires_at' => now()->addHour(),
    ]);
    $outer = DB::transactionLevel();
    $locked = false;
    $interrupt = true;
    DB::listen(function ($query) use ($outer, &$locked, &$interrupt) {
        // Only inspect SQL structure, never record bindings or agent credentials.
        if (str_contains($query->sql, 'from `agents`') && str_contains($query->sql, 'for update')) {
            $locked = DB::transactionLevel() > $outer;
        }
        if ($interrupt && str_starts_with($query->sql, 'update `agent_commands` ')
            && str_contains($query->sql, '`sent_at` = ?')) {
            throw new RuntimeException('fixture interruption');
        }
    });
    expect(fn () => policyResumeReport($authenticated, policyReport()))->toThrow(RuntimeException::class, 'fixture interruption');
    expect($locked)->toBeTrue()
        ->and($pending->refresh()->status)->toBe(AgentCommand::QUEUED)
        ->and($agent->refresh()->latest)->toBe([])
        ->and($agent->samples()->count())->toBe(0);

    $interrupt = false;
    $body = policyResumeReport($authenticated, policyReport())->getData(true);
    expect($body['watch_services'])->toBe(['fixture'])
        ->and($body['commands'][0]['id'])->toBe($pending->public_id)
        ->and($agent->samples()->count())->toBe(1);
    $agent->delete();
    expect(policyResumeReport($authenticated, policyReport())->getStatusCode())->toBe(401);
});

it('honors dispatch settings revoked after the sweep snapshot under repeatable read', function () {
    // Use a real top-level report transaction, independent of RefreshDatabase,
    // so engines enforcing snapshot isolation can restart on a write conflict.
    $default = DB::getDefaultConnection();
    $config = config("database.connections.$default");
    config(['database.connections.policy_report' => $config, 'database.connections.policy_writer' => $config]);
    $writer = DB::connection('policy_writer');
    $keys = [Monitoring::SETTING_COMMANDS, Monitoring::SETTING_AUTO_UPDATE];
    $manifest = tempnam(sys_get_temp_dir(), 'policy-manifest');
    file_put_contents($manifest, json_encode(['version' => '2.0.0', 'base_url' => 'https://example.test', 'files' => [
        'linux-amd64' => ['name' => 'fixture', 'sha256' => str_repeat('a', 64), 'signature' => 'c2ln'],
    ]]));
    config(['cortendesk.agent_manifest' => $manifest]);
    $agent = null;
    $inserted = false;
    try {
        $inserted = $writer->table('settings')->insert(array_map(fn ($key) => ['key' => $key, 'value' => '1'], $keys));
        DB::setDefaultConnection('policy_report');
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $agent = policyMachine('dispatch-snapshot', [], ['os' => 'linux', 'arch' => 'amd64']);
        $pending = $agent->commands()->create([
            'public_id' => (string) Str::ulid(), 'type' => AgentCommand::OS_UPDATE, 'params' => [],
            'status' => AgentCommand::QUEUED, 'expires_at' => now()->addHour(),
        ]);
        $revoked = 0;
        $locked = [];
        DB::listen(function ($query) use ($writer, $keys, &$revoked, &$locked) {
            if (str_contains($query->sql, 'from `settings`') && str_contains($query->sql, 'lock in share mode')) {
                $locked[] = $query->bindings[0];
            }
            if (! $revoked && str_starts_with($query->sql, 'select * from `agent_commands`')
                && str_contains($query->sql, '`status` in')) {
                $revoked = $writer->table('settings')->whereIn('key', $keys)->update(['value' => '0']);
                // Ordinary reads still see both permissions in the old snapshot.
                expect(Monitoring::commandsEnabled())->toBeTrue()->and(Monitoring::autoUpdate())->toBeTrue();
            }
        });
        $input = policyReport() + ['capabilities' => [AgentCommand::AGENT_UPDATE]];
        $body = policyResumeReport($agent, $input)->getData(true);
        expect($revoked)->toBe(2)
            ->and($locked)->toBe($keys)
            ->and($agent->samples()->count())->toBe(1)
            ->and(array_column($body['commands'] ?? [], 'type'))->toBe([])
            ->and($pending->refresh()->status)->toBe(AgentCommand::QUEUED)
            ->and($agent->commands()->count())->toBe(1);
    } finally {
        $agent?->delete();
        DB::setDefaultConnection($default);
        if ($inserted) {
            $writer->table('settings')->whereIn('key', $keys)->delete();
        }
        DB::purge('policy_report');
        DB::purge('policy_writer');
        unlink($manifest);
    }
});

function policyQueuedUpdate(Agent $agent): AgentCommand
{
    return $agent->commands()->create([
        'public_id' => (string) Str::ulid(), 'type' => AgentCommand::AGENT_UPDATE, 'params' => [],
        'status' => AgentCommand::QUEUED, 'expires_at' => now()->addHour(),
    ]);
}

it('never selects a cancellation committed after the initial ordinary lookup under repeatable read', function () {
    $default = DB::getDefaultConnection();
    $config = config("database.connections.$default");
    config(['database.connections.policy_report' => $config, 'database.connections.policy_writer' => $config]);
    $agent = null;
    try {
        DB::setDefaultConnection('policy_report');
        DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $agent = policyMachine('cancel-snapshot', []);
        $pending = policyQueuedUpdate($agent);
        $writer = AgentCommand::on('policy_writer')->findOrFail($pending->id);
        $cancelled = $selected = false;
        // Establish a read view before the agent lock: changing the command's status
        // can itself need a shared parent lock through the (agent_id, status) index.
        DB::connection()->beforeExecuting(function ($sql) use ($agent, &$cancelled) {
            if (! $cancelled && str_starts_with($sql, 'select * from `agents`') && str_contains($sql, 'for update')) {
                DB::table('agents')->where('id', $agent->id)->value('id');
            }
        });
        // A transaction retry can hide a stale selection even when the response is empty.
        AgentCommand::retrieved(function (AgentCommand $row) use ($pending, &$selected) {
            if ($row->getConnectionName() === 'policy_report' && $row->id === $pending->id && $row->status === AgentCommand::QUEUED) {
                $selected = true;
            }
        });
        DB::listen(function ($query) use ($writer, &$cancelled) {
            if (! $cancelled && $query->connectionName === 'policy_report' && str_starts_with($query->sql, 'select `id` from `agents`')) {
                expect(DB::transactionLevel())->toBe(1);
                $cancelled = app(AgentCommands::class)->cancel($writer);
                expect($writer->refresh()->status)->toBe(AgentCommand::CANCELLED)
                    ->and(DB::table('agent_commands')->where('id', $writer->id)->value('status'))->toBe(AgentCommand::QUEUED);
            }
        });
        $body = policyResumeReport($agent, policyReport())->getData(true);
        expect($cancelled)->toBeTrue()->and($selected)->toBeFalse()
            ->and($body)->not->toHaveKey('commands')
            ->and($agent->samples()->count())->toBe(1)
            ->and($pending->refresh()->status)->toBe(AgentCommand::CANCELLED)
            ->and($pending->sent_at)->toBeNull()->and($pending->finished_at)->not->toBeNull();
    } finally {
        $agent?->delete();
        DB::setDefaultConnection($default);
        DB::purge('policy_report');
        DB::purge('policy_writer');
    }
});

it('does not cancel a delivered command through a stale queued model or cancel twice', function () {
    $agent = policyMachine('stale-cancel', []);
    $commands = app(AgentCommands::class);
    $pending = policyQueuedUpdate($agent);
    $other = policyQueuedUpdate($agent);
    expect($commands->cancel($other->fresh()))->toBeTrue()
        ->and(array_column($commands->deliver($agent), 'id'))->toBe([$pending->public_id])
        ->and($commands->cancel($pending))->toBeFalse()
        ->and($pending->refresh()->status)->toBe(AgentCommand::SENT)
        ->and($pending->finished_at)->toBeNull()
        ->and($commands->cancel($other))->toBeFalse();
});

it('omits a command when the queued to sent transition loses its guard', function () {
    $agent = policyMachine('guarded-delivery', []);
    $pending = policyQueuedUpdate($agent);
    // Simulate a lost transition on the same connection, after selection, without another process.
    AgentCommand::retrieved(function (AgentCommand $row) use ($pending) {
        if ($row->id === $pending->id && $row->status === AgentCommand::QUEUED) {
            app(AgentCommands::class)->cancel($pending);
        }
    });
    expect(app(AgentCommands::class)->deliver($agent))->toBe([])
        ->and($pending->refresh()->status)->toBe(AgentCommand::CANCELLED)
        ->and($pending->sent_at)->toBeNull();
});

function policyChecks(Agent $agent, array $input): array
{
    app(AgentReports::class)->report($agent, $input, null);

    return (new FleetCompliance)->report(collect([$agent->refresh()]))['rows'][$agent->id]['checks'];
}

it('distinguishes malformed reported checks from unsupported fleet checks', function (string $key, string $check) {
    $agent = policyMachine('malformed-'.$key, []);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $input = policyReport();
    unset($input['health'][$key]);
    expect(policyChecks($agent, $input)[$check])->toBe('unknown')
        ->and($agent->latest['health'])->not->toHaveKey($key)
        ->and($page->call('$refresh')->viewData('overview')['states']['healthy'])->toBe(1);
    foreach (['invalid', null, 0, 1, []] as $invalid) {
        $input['health'][$key] = $invalid;
        expect(policyChecks($agent, $input)[$check])->toBe('unknown');
        $overview = $page->call('$refresh')->viewData('overview');
        expect($overview['states']['healthy'])->toBe(0)->and($overview['states']['unknown'])->toBe(1)
            ->and($overview['security'][$key])->toBe(['ok' => 0, 'of' => 0])
            ->and(MonitoringDashboard::needsAttention($agent))->toBeFalse();
    }
    expect(policyChecks($agent, policyReport())[$check])->toBe('ok')
        ->and($page->call('$refresh')->viewData('overview')['states']['healthy'])->toBe(1);
})->with([['firewall', 'health'], ['updates', 'updates']]);

it('ignores non-array update values in a stored snapshot without losing reboot failures', function () {
    $input = policyReport();
    $input['health']['updates'] = 'invalid';
    $agent = policyMachine('stored-updates', $input);
    $checks = fn () => (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks'];
    expect($checks()['updates'])->toBe('unknown');
    $agent->latest = ['reboot_pending' => true] + $input;
    expect($checks()['updates'])->toBe('failed');
});

it('only accepts nonnegative integer update counts from reports', function (string $field) {
    $agent = policyMachine('update-counts', []);
    $input = policyReport();
    foreach ([-1, 0.5, 1.5, '-1', '0.5', '0e9', '0', 'invalid', false, null, []] as $bad) {
        $input['health']['updates'][$field] = $bad;
        expect(policyChecks($agent, $input)['updates'])->toBe('unknown');
    }
    $input['health']['updates'][$field] = 1;
    expect(policyChecks($agent, $input)['updates'])->toBe('failed');
    expect(policyChecks($agent, policyReport())['updates'])->toBe('ok');
})->with(['missing', 'failed']);

it('never certifies a filtered or truncated service list and keeps retained failures', function (string $loss) {
    $agent = policyMachine('service-limit', [], ['watch_services' => ['web']]);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $input = policyReport();
    $web = ['name' => 'web', 'state' => 'running'];
    $missing = ['name' => 'web', 'state' => 'missing'];
    $services = $loss === 'filtered' ? [$web] : array_fill(0, 64, $web);
    $input['health']['services'] = $services;
    $input['health']['services_incomplete'] = true; // Sender cannot set server evidence flags.
    expect(policyChecks($agent, $input)['health'])->toBe('ok')
        ->and($page->call('$refresh')->viewData('overview')['states']['healthy'])->toBe(1);
    $input['health']['services_incomplete'] = false;
    $input['health']['services'][] = $loss === 'filtered' ? null : $web;
    expect(policyChecks($agent, $input)['health'])->toBe('unknown')
        ->and($agent->latest['health']['services'])->toHaveCount(count($services));
    $states = $page->call('$refresh')->viewData('overview')['states'];
    expect($states['healthy'])->toBe(0)->and($states['unknown'])->toBe(1);
    $agent->latest = $input;
    expect((new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks']['health'])->toBe('unknown');
    if ($loss === 'truncated') {
        $input['health']['services'][64] = $missing;
        expect(policyChecks($agent, $input)['health'])->toBe('unknown');
    }
    $input['health']['services'][0] = $missing;
    expect(policyChecks($agent, $input)['health'])->toBe('failed')
        ->and($page->call('$refresh')->viewData('overview')['states']['failed'])->toBe(1);
})->with(['filtered', 'truncated']);

it('only credits intact running service names after ingestion and on fleet refresh', function (string $watch, mixed $invalid) {
    $agent = policyMachine('service-identity', [], ['watch_services' => [$watch]]);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $input = policyReport();
    $input['health']['services_incomplete'] = false;
    $bad = ['name' => $invalid, 'state' => 'running'];
    $good = ['name' => $watch, 'state' => 'running'];
    foreach ([
        [[$good, $bad], 'unknown', 'unknown'],
        [[$bad], 'unknown', 'unknown'],
        [[$bad, ['name' => $watch, 'state' => 'missing']], 'failed', 'failed'],
        [[$good], 'ok', 'healthy'],
    ] as [$services, $health, $fleet]) {
        $input['health']['services'] = $services;
        $check = policyChecks($agent, $input)['health'];
        $states = $page->call('$refresh')->viewData('overview')['states'];
        expect($check)->toBe($health)
            ->and($states[$fleet] ?? 0)->toBe(1)
            ->and($states['healthy'])->toBe((int) ($fleet === 'healthy'))
            ->and($agent->latest['health']['services_incomplete'] ?? false)->toBe($health !== 'ok')
            ->and(array_column($agent->latest['health']['services'], 'name'))->toBe($services === [$bad] ? [] : [$watch]);
    }
    $this->assertDatabaseCount('agent_commands', 0);
})->with([
    'overlength prefix' => [str_repeat('a', 128), str_repeat('a', 128).'x'],
    'boolean alias' => ['1', true],
    'integer alias' => ['0', 0],
    'array' => ['web', ['web']],
    'empty' => ['web', ''],
    'blank' => ['web', '   '],
    'unicode blank' => ['web', "\u{00a0}"],
    'wide characters' => [str_repeat('界', 128), str_repeat('界', 129)],
]);

it('checks running service identities in stored snapshots without coercion', function () {
    $agent = policyMachine('stored-services', [], ['watch_services' => ['1']]);
    $input = policyReport();
    $running = ['name' => '1', 'state' => 'running'];
    $check = function (array $services) use ($agent, $input) {
        $input['health']['services'] = $services;
        $agent->latest = $input;

        return (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks']['health'];
    };
    expect($check([$running]))->toBe('ok');
    foreach ([true, 1, ' ', str_repeat('a', 129), ['1']] as $name) {
        $bad = ['name' => $name, 'state' => 'running'];
        expect($check([$bad]))->toBe('unknown')
            ->and($check([$running, $bad]))->toBe('unknown')
            ->and($check([$bad, ['name' => '1', 'state' => 'stopped']]))->toBe('failed');
    }
});

it('does not trim an overlength service name into a watched identity at the report endpoint', function () {
    $watch = str_repeat('x', 128);
    $agent = policyMachine('service-endpoint', [], ['watch_services' => [$watch]]);
    $secret = $agent->rotateSecret();
    $agent->save();
    $headers = ['Authorization' => 'Bearer '.$agent->public_id.'.'.$secret];
    $input = policyReport();
    foreach ([[$watch.' ', 'unknown'], [$watch, 'ok']] as [$name, $expected]) {
        $input['health']['services'] = [['name' => $name, 'state' => 'running']];
        $this->postJson('/agent/v1/report', $input, $headers)->assertOk()->assertJsonMissingPath('commands');
        $row = (new FleetCompliance)->report(collect([$agent->refresh()]))['rows'][$agent->id];
        expect($row['checks']['health'])->toBe($expected);
    }
});

it('rejects embedded controls in service names from the watch editor through fleet refresh', function (string $name) {
    $agent = policyMachine('service-control', []);
    $secret = $agent->rotateSecret();
    $agent->save();
    $headers = ['Authorization' => 'Bearer '.$agent->public_id.'.'.$secret];
    $admin = User::factory()->admin()->create();
    Livewire::actingAs($admin)->test(AgentDetail::class, ['agentId' => $agent->id])
        ->call('editWatch')->set('watchInput', "web\n".$name)->call('saveWatch');
    expect($agent->refresh()->watch_services)->toBe(['web']);

    $page = Livewire::test(MonitoringDashboard::class);
    $input = policyReport();
    $web = ['name' => 'web', 'state' => 'running'];
    $input['health']['services'] = [$web, ['name' => $name, 'state' => 'running']];
    $agent->latest = $input;
    $health = fn () => (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks']['health'];
    $direct = $health();
    $this->postJson('/agent/v1/report', $input, $headers)->assertOk()->assertJsonMissingPath('commands');
    $agent->refresh();
    $states = $page->call('$refresh')->viewData('overview')['states'];
    expect($health())->toBe('unknown')->and($direct)->toBe('unknown')
        ->and($states['healthy'])->toBe(0)->and($states['unknown'])->toBe(1)
        ->and(array_column($agent->latest['health']['services'], 'name'))->toBe(['web'])
        ->and($agent->latest['health']['services_incomplete'])->toBeTrue();

    $input['health']['services'] = [$web];
    $this->postJson('/agent/v1/report', $input, $headers)->assertOk()->assertJsonMissingPath('commands');
    $agent->refresh();
    expect($health())->toBe('ok')->and($page->call('$refresh')->viewData('overview')['states']['healthy'])->toBe(1);
})->with(['nul' => "bad\0name", 'unit separator' => "bad\x1fname", 'delete' => "bad\x7fname"]);

it('keeps anonymous service failures without creating a named issue on fleet refresh', function (array $failure) {
    $agent = policyMachine('anonymous-service', [], ['watch_services' => ['web']]);
    $secret = $agent->rotateSecret();
    $agent->save();
    $headers = ['Authorization' => 'Bearer '.$agent->public_id.'.'.$secret];
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $input = policyReport();
    $web = ['name' => 'web', 'state' => 'running'];
    $input['health']['services'] = [$web, $failure + ['display' => 'web']];
    $health = fn () => (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks']['health'];
    $agent->latest = $input;
    expect($health())->toBe('failed');
    $this->postJson('/agent/v1/report', $input, $headers)->assertOk()->assertJsonMissingPath('commands');
    $agent->refresh();
    $states = $page->call('$refresh')->viewData('overview')['states'];
    expect($health())->toBe('failed')->and($states['failed'])->toBe(1)->and($states['healthy'])->toBe(0)
        ->and($agent->allIssues())->toBeEmpty()
        ->and(array_column($agent->latest['health']['services'], 'name'))->toBe(['web'])
        ->and($agent->latest['health']['services_incomplete'])->toBeTrue();

    $agent->latest = $input;
    expect($agent->allIssues())->toBeEmpty();
    $input['health']['services'] = [$web];
    $input['health']['services_unidentified_failure'] = true; // Only ingestion may set this flag.
    expect(policyChecks($agent, $input)['health'])->toBe('ok')
        ->and($page->call('$refresh')->viewData('overview')['states']['healthy'])->toBe(1);
})->with([
    'no name' => [['state' => 'stopped']],
    'missing service' => [['state' => 'missing']],
    'control in name' => [['name' => "bad\0name", 'state' => 'stopped']],
    'non-string name' => [['name' => true, 'state' => 'missing']],
]);

it('retains anonymous failure evidence independently of the named service limit', function () {
    $agent = policyMachine('anonymous-only', []);
    $input = policyReport();
    foreach ([[], array_fill(0, 65, ['name' => 'web', 'state' => 'running'])] as $named) {
        $input['health']['services'] = [...$named, ['state' => 'stopped']];
        $agent->latest = $input;
        expect((new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks']['health'])->toBe('failed')
            ->and(policyChecks($agent, $input)['health'])->toBe('failed')
            ->and($agent->latest['health']['services'])->toHaveCount(min(count($named), 64))
            ->and($agent->allIssues())->toBeEmpty();
    }
});

it('keeps wholly filtered service reports distinct from no watches', function () {
    $agent = policyMachine('empty-services', []);
    $input = policyReport();
    $input['health']['services'] = [];
    expect(policyChecks($agent, $input)['health'])->toBe('ok');
    foreach ([[null], 'invalid'] as $services) {
        $input['health']['services'] = $services;
        expect(policyChecks($agent, $input)['health'])->toBe('unknown');
    }
});

it('keeps the overview legend, feeds and counts together when time advances during render', function (string $lookup) {
    $input = policyReport();
    $input['health']['collected_at'] = now()->subHours(24)->timestamp;
    $input['health']['services'] = [['name' => 'web', 'display' => 'Web', 'state' => 'stopped']];
    policyMachine('service-boundary', $input);
    $heartbeat = policyMachine('heartbeat-boundary', policyReport(), ['last_seen_at' => now()->subSeconds(Monitoring::onlineWindow())]);

    // Cross both inclusive boundaries either before the feeds or during the release lookup.
    $start = now();
    $advance = fn () => $this->travelTo($start->copy()->addSecond());
    if ($lookup === 'releases') {
        Cache::put(RustDeskReleases::CACHE_KEY, ['1.11.0' => []]);
        app('events')->listen(CacheHit::class, function (CacheHit $hit) use ($advance) {
            if ($hit->key === RustDeskReleases::CACHE_KEY) {
                $advance();
            }
        });
    } else {
        DB::listen(function ($query) use ($advance) {
            if ($query->bindings === [Monitoring::SETTING_INTERVAL]) {
                $advance();
            }
        });
    }

    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $overview = $page->viewData('overview');
    expect(now()->timestamp)->toBe($start->timestamp + 1)
        ->and($overview['states']['attention'])->toBe(1)
        ->and($overview['states']['offline'])->toBe(0)
        ->and($overview['offline'])->toBeEmpty();
    $page->assertSee('Web stopped')->assertDontSee('All clear')
        ->assertViewHas('attentionCount', 1)->assertViewHas('onlineCount', 2)->assertViewHas('offlineCount', 0);

    $page->call('$refresh')->assertDontSee('Web stopped')
        ->assertViewHas('attentionCount', 0)->assertViewHas('onlineCount', 1)->assertViewHas('offlineCount', 1);
    $overview = $page->viewData('overview');
    expect($overview['states']['unknown'])->toBe(1)
        ->and($overview['states']['attention'])->toBe(0)
        ->and($overview['attention'])->toBeEmpty()
        ->and($overview['offline']->pluck('id')->all())->toBe([$heartbeat->id]);
})->with(['releases', 'online window']);

it('keeps stale service-only reports unknown without a watch on fleet refresh', function (array $service, string $fresh) {
    $dated = policyMachine('dated-check', []);
    $health = ['services' => [$service]];
    $atLimit = ['collected_at' => now()->subDay()->timestamp] + $health;
    $checks = policyChecks($dated, ['health' => $atLimit]);
    expect($checks['health'])->toBe(in_array($fresh, ['attention', 'failed'], true) ? 'failed' : 'unknown');
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    expect($page->viewData('overview')['states'][$fresh])->toBe(1);

    $this->travel(1)->second();
    $undated = policyMachine('untimed-check', []);
    policyChecks($undated, ['health' => $health]);
    policyChecks(policyMachine('unsupported-check', []), []);
    policyChecks(policyMachine('empty-check', []), ['health' => ['services' => []]]);

    $states = $page->call('$refresh')->viewData('overview')['states'];
    expect($states['healthy'])->toBe(2)->and($states['unknown'])->toBe(2)
        ->and($states['attention'])->toBe(0)->and($states['failed'] ?? 0)->toBe(0);
    $page->call('showMachines', 'healthy')->assertSee('unsupported-check')->assertSee('empty-check')
        ->assertDontSee('dated-check')->assertDontSee('untimed-check')
        ->call('showMachines', 'unknown')->assertSee('dated-check')->assertSee('untimed-check')
        ->assertDontSee('unsupported-check')->assertDontSee('empty-check');

    $rows = (new FleetCompliance)->report(collect([$dated, $undated]))['rows'];
    foreach ([$dated, $undated] as $agent) {
        expect((new MonitoringEvidence($agent))->serviceState([]))->toBe('unknown')
            ->and($rows[$agent->id]['checks']['health'])->toBe('unknown')
            ->and($agent->allIssues())->toBeEmpty();
    }
})->with([
    'running' => [['name' => 'web', 'state' => 'running'], 'healthy'],
    'stopped' => [['name' => 'web', 'state' => 'stopped'], 'attention'],
    'missing' => [['name' => 'web', 'state' => 'missing'], 'failed'],
    'anonymous failure' => [['state' => 'stopped'], 'failed'],
    'incomplete' => [['state' => 'running'], 'unknown'],
]);

it('requires evidence for each watched service and prioritizes explicit failures', function () {
    $agent = policyMachine('services', [], ['watch_services' => ['web', 'db']]);
    $input = policyReport();
    $web = ['name' => 'web', 'state' => 'running'];
    $db = ['name' => 'db', 'state' => 'running'];
    expect(policyChecks($agent, $input)['health'])->toBe('unknown');
    foreach ([
        [[], 'unknown'],
        [[$web, ['name' => 'other', 'state' => 'running']], 'unknown'],
        [[$web, ['name' => 'db']], 'unknown'],
        [[$web, $db], 'ok'],
        [[['name' => 'web', 'state' => 'stopped']], 'failed'],
        [[$web, ['name' => 'db', 'state' => 'missing']], 'failed'],
    ] as [$services, $expected]) {
        $input['health']['services'] = $services;
        expect(policyChecks($agent, $input)['health'])->toBe($expected);
    }
});

it('keeps watched service failures and incomplete coverage out of healthy even after acknowledgment', function () {
    $agent = policyMachine('watch-poll', [], ['watch_services' => ['web', 'db']]);
    $input = policyReport();
    $web = ['name' => 'web', 'state' => 'running'];
    $db = ['name' => 'db', 'state' => 'running'];
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    foreach ([
        [null, 'unknown', 'unknown'],
        [[], 'unknown', 'unknown'],
        [[$web], 'unknown', 'unknown'],
        [[$web, ['name' => 'db']], 'unknown', 'unknown'],
        [[$web, $db], 'ok', 'healthy'],
        [[['name' => 'db', 'state' => 'missing']], 'failed', 'failed'],
        [[['name' => 'db', 'state' => 'stopped']], 'failed', 'attention'],
    ] as [$services, $health, $fleet]) {
        if ($services !== null) {
            $input['health']['services'] = $services;
        }
        expect(policyChecks($agent, $input)['health'])->toBe($health);
        $states = $page->call('$refresh')->viewData('overview')['states'];
        expect($states['healthy'])->toBe((int) ($fleet === 'healthy'))->and($states[$fleet])->toBe(1);
    }
    $agent->forceFill(['acknowledged_issues' => ['service_stopped:db' => true]])->save();
    expect(policyChecks($agent, $input)['health'])->toBe('failed')
        ->and(MonitoringDashboard::needsAttention($agent))->toBeFalse();
    $page->call('$refresh')->assertViewHas('overview', fn ($o) => $o['states']['failed'] === 1)
        ->call('showMachines', 'healthy')->assertDontSee('watch-poll')
        ->call('showMachines', 'failed')->assertSee('watch-poll');
});

it('does not coerce RustDesk flags into boolean evidence', function () {
    config(['monitoring_policy.min_rustdesk' => '1.9.0']);
    $agent = policyMachine('rustdesk-flags', []);
    $input = policyReport();
    foreach (['false', 'true', 1, 0, null, []] as $bad) {
        $input['rustdesk']['installed'] = $input['rustdesk']['running'] = $bad;
        expect(policyChecks($agent, $input)['rustdesk'])->toBe('unknown')
            ->and($agent->latest['rustdesk']['installed'])->toBeNull()
            ->and($agent->latest['rustdesk']['running'])->toBeNull();
    }
    unset($input['rustdesk']['installed'], $input['rustdesk']['running']);
    expect(policyChecks($agent, $input)['rustdesk'])->toBe('unknown')
        ->and($agent->latest['rustdesk']['installed'])->toBeNull()
        ->and($agent->latest['rustdesk']['running'])->toBeNull();
    expect(policyChecks($agent, policyReport())['rustdesk'])->toBe('ok');
});

it('only flags RustDesk stopped on an enabled online agent with an explicit negative report', function () {
    config(['monitoring_policy.compliance' => false]);
    $agent = policyMachine('rustdesk-issue', []);
    $reports = app(AgentReports::class);
    $keys = fn () => array_column($agent->refresh()->allIssues(), 'key');
    foreach ([['installed' => true], ['installed' => true, 'running' => 0], ['running' => false]] as $flags) {
        $reports->report($agent, ['rustdesk' => $flags], null);
        expect($keys())->toBe([])->and(MonitoringDashboard::needsAttention($agent))->toBeFalse();
    }
    $reports->report($agent, ['rustdesk' => ['installed' => true, 'running' => false]], null);
    expect($keys())->toBe(['rustdesk_stopped'])->and(MonitoringDashboard::needsAttention($agent))->toBeTrue();
    $agent->update(['enabled' => false]);
    expect($keys())->toBe([]);
    $agent->update(['enabled' => true]);
    $this->travel(Monitoring::onlineWindow() + 1)->seconds();
    expect($keys())->toBe([]);
});

it('shows unknown RustDesk status on detail polls unless the agent reports a boolean', function (array $flags) {
    config(['monitoring_policy.compliance' => false]);
    $agent = policyMachine('rustdesk-detail', []);
    $reports = app(AgentReports::class);
    $reports->report($agent, policyReport(), null);
    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test(AgentDetail::class, ['agentId' => $agent->id])->assertSee('Service running');

    $reports->report($agent, ['rustdesk' => $flags], null);
    $panel = Str::between($page->call('$refresh')->html(), 'RustDesk health', '</ul>');
    expect($panel)->toContain('Unknown', 'rd-mon-dot-muted')
        ->not->toContain('Service not running', 'Service running', 'RustDesk not installed', 'rd-mon-dot-bad');

    $reports->report($agent, ['rustdesk' => ['installed' => true, 'running' => false]], null);
    $page->call('$refresh')->assertSee('Service not running');
    $reports->report($agent, ['rustdesk' => ['installed' => false]], null);
    $page->call('$refresh')->assertSee('RustDesk not installed')->assertDontSee('Service not running');
})->with([
    'missing installation' => [[]],
    'invalid installation' => [['installed' => 'false', 'running' => false]],
    'missing runtime' => [['installed' => true]],
    'invalid runtime' => [['installed' => true, 'running' => 0]],
]);

it('requires explicit reboot evidence for passing updates without hiding failures', function () {
    $agent = policyMachine('reboot-evidence', []);
    $input = policyReport();
    foreach (['false', '0', 0, 1, null, []] as $bad) {
        $input['reboot_pending'] = $bad;
        expect(policyChecks($agent, $input)['updates'])->toBe('unknown')
            ->and($agent->latest['reboot_pending'])->toBeNull();
    }
    unset($input['reboot_pending']);
    expect(policyChecks($agent, $input)['updates'])->toBe('unknown');
    $input['health']['updates']['missing'] = 1;
    expect(policyChecks($agent, $input)['updates'])->toBe('failed');
    expect(policyChecks($agent, ['reboot_pending' => true])['updates'])->toBe('failed');
    expect(policyChecks($agent, policyReport())['updates'])->toBe('ok');
});

it('does not display an unreported reboot flag as not needed on detail polls', function () {
    $agent = policyMachine('reboot-detail', []);
    $input = policyReport();
    app(AgentReports::class)->report($agent, $input, null);
    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test(AgentDetail::class, ['agentId' => $agent->id])->assertSee('Not needed');
    unset($input['reboot_pending']);
    app(AgentReports::class)->report($agent, $input, null);
    $page->call('$refresh')->assertDontSee('Not needed')->assertSee('<div class="rd-mon-tile-value">Unknown</div>', false);
});

it('labels fleet health and reboot checks without strategy-specific wording', function () {
    config(['monitoring_policy.compliance' => true]);
    policyMachine('localized-checks', policyReport());
    app()->setLocale('uk');
    Livewire::actingAs(User::factory()->admin()->create(['locale' => 'uk']))
        ->test(MonitoringDashboard::class, ['tab' => 'compliance'])
        ->assertSee('Відповідність парку пристроїв вимогам')
        ->assertSee('Оновлення та перезавантаження')->assertSee('Перевірки стану');
});

it('expires slow evidence across compliance, overview and detail on the same poll', function () {
    $input = policyReport();
    $input['health']['collected_at'] = now()->subDay()->timestamp;
    $agent = policyMachine('slow-snapshot', $input);
    $viewer = User::factory()->admin()->create();
    $overview = Livewire::actingAs($viewer)->test(MonitoringDashboard::class);
    $detail = Livewire::test(AgentDetail::class, ['agentId' => $agent->id]);
    expect($overview->viewData('overview')['updatesClear'])->toBeTrue()
        ->and($detail->html())->toContain('rd-mon-count-value">0');

    $this->travel(1)->second();
    foreach ([$input['health']['collected_at'], null, now()->addSecond()->timestamp, (string) now()->timestamp] as $time) {
        $input['health']['collected_at'] = $time;
        foreach ([0, 7] as $n) {
            $input['health']['updates'] = ['missing' => $n, 'failed' => $n];
            $checks = policyChecks($agent, $input);
            $o = $overview->call('$refresh')->viewData('overview');
            expect($checks['updates'])->toBe('unknown')->and($checks['health'])->toBe('unknown')
                ->and($o['updatesClear'])->toBeFalse()->and($o['updatesMissing'])->toBe(0)
                ->and($o['security']['updates'])->toBe(['ok' => 0, 'of' => 0])
                ->and($o['security']['firewall'])->toBe(['ok' => 0, 'of' => 0])
                ->and(array_column($agent->issues(), 'key'))->not->toContain('updates_failed')
                ->and($detail->call('$refresh')->html())->not->toContain('rd-mon-count-value');
        }
    }
    $input['reboot_pending'] = true;
    expect(policyChecks($agent, $input)['updates'])->toBe('failed')
        ->and($overview->call('$refresh')->viewData('overview')['rebootPending'])->toBe(1);
});

it('requires a clear reboot and both counts for an overview update pass', function () {
    $agent = policyMachine('updates-poll', []);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    foreach ([[null, 0, 'unknown'], [true, 0, 'failed'], [null, 1, 'failed'], [false, 0, 'ok']] as [$reboot, $failed, $state]) {
        $input = policyReport();
        $input['reboot_pending'] = $reboot;
        $input['health']['updates']['failed'] = $failed;
        expect(policyChecks($agent, $input)['updates'])->toBe($state);
        $o = $page->call('$refresh')->viewData('overview');
        expect($o['security']['updates'])->toBe(['ok' => (int) ($state === 'ok'), 'of' => (int) ($state !== 'unknown')])
            ->and($o['updatesClear'])->toBe($state === 'ok');
    }
});

it('agrees on each platform check across the matrix and security counts', function (string $key, array $good, array $bad) {
    $agent = policyMachine('platform-poll', []);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    foreach ([
        [[$good], 'ok'], [[], 'unknown'], [[[]], 'unknown'], [[$good, []], 'unknown'],
        [[$good, null], 'unknown'], [false, 'unknown'], [[$good, [], $bad], 'failed'],
    ] as [$items, $expected]) {
        $input = policyReport();
        $input['health'][$key] = $items;
        expect(policyChecks($agent, $input)['health'])->toBe($expected);
        $o = $page->call('$refresh')->viewData('overview');
        expect($o['security'][$key])->toBe(['ok' => (int) ($expected === 'ok'), 'of' => (int) ($expected !== 'unknown')]);
    }
})->with([
    'antivirus' => ['antivirus', ['enabled' => true, 'up_to_date' => true], ['up_to_date' => false]],
    'smart' => ['smart', ['healthy' => true], ['healthy' => false]],
    'encryption' => ['encryption', ['encrypted' => true], ['encrypted' => false]],
]);

it('never certifies an overflowing platform list directly or after bounded ingestion', function (string $key, int $cap, array $good, array $bad) {
    $input = policyReport();
    $input['health'][$key] = array_fill(0, $cap, $good);
    $agent = policyMachine('cap-fixture', []);
    $direct = function (array $report) use ($agent) {
        $agent->latest = $report;

        return (new FleetCompliance)->report(collect([$agent]))['rows'][$agent->id]['checks']['health'];
    };
    expect($direct($input))->toBe('ok')->and(policyChecks($agent, $input)['health'])->toBe('ok');
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    foreach ([$bad, $good] as $extra) {
        $input['health'][$key][$cap] = $extra;
        $raw = $direct($input);
        $normalized = policyChecks($agent, $input)['health'];
        expect($normalized)->toBe('unknown')->and($raw)->toBe($extra === $bad ? 'failed' : 'unknown')
            ->and($agent->latest['health'][$key])->toHaveCount($cap);
        $overview = $page->call('$refresh')->viewData('overview');
        expect($overview['security'][$key]['ok'])->toBe(0)->and($overview['states']['healthy'])->toBe(0);
    }
    $input['health'][$key][$cap - 1] = $bad;
    expect($direct($input))->toBe('failed')->and(policyChecks($agent, $input)['health'])->toBe('failed');
})->with([
    'antivirus' => ['antivirus', 8, ['enabled' => true, 'up_to_date' => true], ['enabled' => false]],
    'smart' => ['smart', 32, ['healthy' => true], ['healthy' => false]],
    'encryption' => ['encryption', 32, ['encrypted' => true], ['encrypted' => false]],
]);

it('mutes incomplete security and per-drive SMART evidence on detail polls', function () {
    $agent = policyMachine('security-poll', []);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(AgentDetail::class, ['agentId' => $agent->id]);
    $input = policyReport();
    $input['disks'] = [['mount' => '/', 'total' => 100, 'used' => 10]];
    $input['health']['smart'] = [['device' => 'fixture-a'], ['device' => 'fixture-b', 'healthy' => 1]];
    foreach ([[['enabled' => true]], [['up_to_date' => true]], []] as $products) {
        $input['health']['antivirus'] = $products;
        $input['health']['encryption'] = $products ? [['volume' => '/']] : [];
        policyChecks($agent, $input);
        $html = $page->call('$refresh')->html();
        $security = Str::between($html, 'Security posture', '</ul>');
        expect(substr_count($security, 'rd-mon-dot-muted'))->toBe(2)
            ->and($security)->not->toContain('rd-mon-dot-bad', 'Current')
            ->and(Str::between($html, 'fixture-a', 'fixture-b'))->toContain('Unknown')
            ->and($html)->not->toContain('SMART healthy', 'SMART warning');
    }
    $input['health']['antivirus'] = [['enabled' => true, 'up_to_date' => true]];
    $input['health']['encryption'] = [['encrypted' => true]];
    $input['health']['smart'] = [['healthy' => true]];
    policyChecks($agent, $input);
    $page->call('$refresh')->assertSee('SMART healthy')->assertSee('Current');
    $input['health']['antivirus'][] = ['up_to_date' => false];
    $input['health']['encryption'][] = ['encrypted' => false];
    $input['health']['smart'] = [['healthy' => false]];
    policyChecks($agent, $input);
    $page->call('$refresh')->assertSee('SMART warning')->assertSee('Out of date')->assertDontSee('SMART healthy');
});

it('only claims installed now in the upgrade form with current explicit installation evidence', function () {
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    Cache::put(RustDeskReleases::CACHE_KEY, ['1.11.0' => []]);
    $agent = policyMachine('upgrade-form', []);
    $input = policyReport() + ['capabilities' => [AgentCommand::RUSTDESK_UPGRADE]];
    policyChecks($agent, $input);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(AgentDetail::class, ['agentId' => $agent->id])
        ->call('openAction', AgentCommand::RUSTDESK_UPGRADE)->assertSee('Installed now: 1.10.0.');
    foreach ([[], ['installed' => false], ['installed' => 'yes'], ['installed' => 1]] as $flags) {
        policyChecks($agent, ['rustdesk' => $flags + ['version' => '1.10.0']] + $input);
        $html = $page->call('$refresh')->assertSee('1.11.0')->html();
        expect(str_contains($html, 'Installed now:'))->toBeFalse();
    }
    policyChecks($agent, $input);
    $page->call('$refresh')->assertSee('Installed now: 1.10.0.');
    $this->travel(Monitoring::onlineWindow() + 1)->seconds();
    $page->call('$refresh')->assertSee('1.11.0')->assertDontSee('Installed now:')->assertDontSee('Service running');
    $this->assertDatabaseCount('agent_commands', 0);
});

it('keeps incomplete reported checks out of the healthy legend and filter without inventing alerts', function () {
    policyMachine('confirmed-snapshot', policyReport());
    foreach ([
        ['collected_at' => now()->subDays(2)->timestamp], ['collected_at' => null],
        ['antivirus' => [['enabled' => true]]], ['smart' => [[]]], ['encryption' => []],
    ] as $i => $change) {
        $input = policyReport();
        $input['health'] = $change + $input['health'];
        policyMachine('uncertain-snapshot-'.$i, $input);
    }
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $o = $page->viewData('overview');
    expect($o['states']['healthy'])->toBe(1)->and($o['states']['unknown'])->toBe(5)
        ->and($o['states']['attention'])->toBe(0);
    $page->assertSee('Unknown')->call('showMachines', 'healthy')
        ->assertSee('confirmed-snapshot')->assertDontSee('uncertain-snapshot')
        ->call('showMachines', 'unknown')->assertDontSee('confirmed-snapshot')->assertSee('uncertain-snapshot');
    $this->assertDatabaseCount('agent_commands', 0);
});

it('evaluates a fleet against one online window including its exact boundary', function () {
    config(['monitoring_policy.min_agent' => '1.2.3']);
    $window = Monitoring::onlineWindow();
    $agents = collect([0, $window, $window + 1, -1])->map(fn ($seconds) => policyMachine(
        'boundary-'.$seconds, policyReport(), ['last_seen_at' => now()->subSeconds($seconds)],
    ));
    $reads = 0;
    DB::listen(function ($query) use (&$reads) {
        if (str_contains($query->sql, 'from `settings`')) {
            $reads++;
        }
    });
    $report = (new FleetCompliance)->report($agents);
    expect($report['counts'])->toBe(['ok' => 2, 'failed' => 0, 'unknown' => 2])->and($reads)->toBe(1);
});

it('never calls mixed negative and incomplete evidence healthy when there is no separate alert', function () {
    $input = policyReport();
    $input['health']['encryption'] = [['encrypted' => true], [], ['encrypted' => false]];
    $agent = policyMachine('negative-volume', $input);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $o = $page->viewData('overview');
    expect($o['security']['encryption'])->toBe(['ok' => 0, 'of' => 1])
        ->and($o['states']['healthy'])->toBe(0)->and($o['states']['failed'])->toBe(1)
        ->and(MonitoringDashboard::needsAttention($agent))->toBeFalse();
    $page->call('showMachines', 'healthy')->assertDontSee('negative-volume')
        ->call('showMachines', 'failed')->assertSee('negative-volume');
});

it('excludes incomplete update pairs from the overview pass count', function () {
    $agent = policyMachine('overview-updates', []);
    $reports = app(AgentReports::class);
    $reports->report($agent, policyReport(), null);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class)
        ->assertViewHas('overview', fn ($o) => $o['security']['updates'] === ['ok' => 1, 'of' => 1]);
    foreach (['failed', 'missing'] as $field) {
        $input = policyReport();
        $input['health']['updates'][$field] = -1;
        $reports->report($agent, $input, null);
        $page->call('$refresh')
            ->assertViewHas('overview', fn ($o) => $o['security']['updates'] === ['ok' => 0, 'of' => 0]);
    }
});

it('avoids a green update summary when counts or reboot evidence are incomplete', function () {
    $agent = policyMachine('overview-summary', []);
    $reports = app(AgentReports::class);
    $reports->report($agent, policyReport(), null);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class);
    $tile = fn (string $tone) => '/rd-stat rd-tone-'.$tone.'">\s*<div class="rd-stat-head">\s*<span class="rd-stat-icon"><i class="ri-download-cloud-2-line"/';
    expect($page->html())->toMatch($tile('green'));
    $input = policyReport();
    $input['health']['updates']['missing'] = 0.5;
    $reports->report($agent, $input, null);
    expect($page->call('$refresh')->html())->toMatch($tile('muted'));
    $input = policyReport();
    unset($input['reboot_pending']);
    $reports->report($agent, $input, null);
    expect($page->call('$refresh')->html())->toMatch($tile('muted'));
});

it('holds new and retry deliveries outside the window without extending expiry or changing command permissions', function () {
    // Transactional fixtures only. No enrollment, queue API, report endpoint or agent process.
    $this->travelTo(now()->parse('2026-12-27 23:59:59 UTC'));
    config(['monitoring_policy.maintenance_utc' => 'Mon 00:00-01:00']);
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    $agent = policyMachine('inert-fixture', []);
    $commands = app(AgentCommands::class);
    $ids = [];
    foreach ([...AgentCommand::ACTIONS, AgentCommand::AGENT_UPDATE] as $type) {
        $retry = $type === AgentCommand::OS_UPDATE;
        $fixture = $agent->commands()->create([
            'public_id' => (string) Str::ulid(), 'type' => $type,
            'params' => [], 'status' => $retry ? AgentCommand::SENT : AgentCommand::QUEUED,
            'sent_at' => $retry ? now()->subMinutes(20) : null, 'expires_at' => now()->addHour(),
        ]);
        $ids[$type] = $fixture->public_id;
    }
    $expired = $agent->commands()->create([
        'public_id' => (string) Str::ulid(), 'type' => AgentCommand::REBOOT, 'params' => [],
        'status' => AgentCommand::QUEUED, 'expires_at' => now()->subSecond(),
    ]);
    expect($commands->deliver($agent))->toBe([])
        ->and($expired->refresh()->status)->toBe(AgentCommand::EXPIRED)
        ->and($agent->commands()->where('status', AgentCommand::QUEUED)->count())->toBe(3)
        ->and($agent->commands()->where('status', AgentCommand::SENT)->sole()->sent_at->timestamp)->toBe(now()->subMinutes(20)->timestamp);
    $this->travel(1)->second();
    Setting::put(Monitoring::SETTING_COMMANDS, '0');
    expect(array_column($commands->deliver($agent), 'id'))->toBe([$ids[AgentCommand::AGENT_UPDATE]]);
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    expect(array_column($commands->deliver($agent), 'id'))->toBe(array_values(array_slice($ids, 0, 3)))
        ->and($commands->deliver($agent))->toBe([]);
});

it('evaluates half-open weekly ranges in UTC including Sunday rollover and rejects an entire malformed schedule', function () {
    expect(MaintenanceWindow::open())->toBeTrue();
    config(['monitoring_policy.maintenance_utc' => 'Wed 01:00-02:00, Sun 23:00-01:00']);
    foreach ([
        '2026-12-27 22:59:59 UTC' => false,
        '2026-12-27 23:00:00 UTC' => true,
        '2026-12-27 19:59:59 -05:00' => true,
        '2026-12-28 01:00:00 UTC' => false,
        '2026-12-27 00:30:00 UTC' => false,
        '2026-12-30 01:30:00 UTC' => true,
    ] as $time => $open) {
        $this->travelTo(now()->parse($time));
        expect(MaintenanceWindow::open())->toBe($open);
    }
    foreach ([false, null, ' ', 'Wed 01:00-01:00', 'Wed 00:00-24:00', 'Wed 01:00-03:00,typo', 'Wed 01:60-03:00'] as $invalid) {
        config(['monitoring_policy.maintenance_utc' => $invalid]);
        expect(MaintenanceWindow::open())->toBeFalse();
    }
});

it('does not release a timed reboot across the closing boundary or any unrecognized action', function () {
    $this->travelTo(now()->parse('2026-12-28 00:55:00 UTC'));
    config(['monitoring_policy.maintenance_utc' => 'Mon 00:00-01:00']);
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    $agent = policyMachine('timing-fixture', []);
    $blocked = [];
    foreach ([[AgentCommand::REBOOT, 300], ['unsupported', 0], [AgentCommand::REBOOT, -1]] as [$type, $delay]) {
        $blocked[] = $agent->commands()->create([
            'public_id' => (string) Str::ulid(), 'type' => $type, 'params' => ['delay' => $delay],
            'status' => AgentCommand::QUEUED, 'expires_at' => now()->addHour(),
        ]);
    }
    $safe = $agent->commands()->create([
        'public_id' => (string) Str::ulid(), 'type' => AgentCommand::REBOOT, 'params' => ['delay' => 299],
        'status' => AgentCommand::QUEUED, 'expires_at' => now()->addHour(),
    ]);
    expect(array_column(app(AgentCommands::class)->deliver($agent), 'id'))->toBe([$safe->public_id]);
    foreach ($blocked as $command) {
        expect($command->refresh()->sent_at)->toBeNull();
    }
});

it('surfaces the UTC restriction to operators on both approval screens without invoking an action', function () {
    $this->travelTo(now()->parse('2026-12-28 00:55:00 UTC'));
    config(['monitoring_policy.maintenance_utc' => 'Tue 01:00-03:00']);
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    $agent = policyMachine('window-fixture', []);
    $agent->forceFill(['capabilities' => [AgentCommand::REBOOT]])->save();
    $admin = User::factory()->admin()->create();
    Livewire::actingAs($admin)->test(MonitoringDashboard::class)->call('setTab', 'machines')
        ->assertSee('Maintenance (UTC)')->assertSee('Tue 01:00-03:00')->assertSee('Pending');
    $detail = Livewire::actingAs($admin)->test(AgentDetail::class, ['agentId' => $agent->id])
        ->assertSee('Maintenance (UTC)')->assertSee('Tue 01:00-03:00')->assertSee('Pending');
    $this->travel(1)->day();
    $this->travel(5)->minutes();
    $detail->call('$refresh')->assertSee('Active');
    config(['monitoring_policy.maintenance_utc' => 'bad-schedule']);
    $detail->call('$refresh')->assertSee('Failed')->assertDontSee('bad-schedule');
    config(['monitoring_policy.maintenance_utc' => '']);
    $detail->call('$refresh')->assertDontSee('Maintenance (UTC)');
    $this->assertDatabaseCount('agent_commands', 0);
});

it('holds expired retries even at the inclusive window start', function () {
    $this->travelTo(now()->parse('2026-12-28 02:00:00 UTC'));
    config(['monitoring_policy.maintenance_utc' => 'Mon 02:00-03:00']);
    Setting::put(Monitoring::SETTING_COMMANDS, '1');
    $agent = policyMachine('retry-fixture', []);
    foreach ([AgentCommand::SENT, AgentCommand::QUEUED] as $status) {
        $agent->commands()->create([
            'public_id' => (string) Str::ulid(), 'type' => AgentCommand::OS_UPDATE, 'params' => [],
            'status' => $status, 'sent_at' => $status === AgentCommand::SENT ? now()->subMinutes(20) : null,
            'expires_at' => now(),
        ]);
    }
    expect(app(AgentCommands::class)->deliver($agent))->toBe([]);
});

it('keeps the hidden tab off by default and starts a scoped compliance page independently of machine filters', function () {
    $agent = policyMachine('fixture-page', policyReport('1.0.0'), ['agent_version' => '1.0.0']);
    $page = Livewire::actingAs(User::factory()->admin()->create())->test(MonitoringDashboard::class)
        ->call('setTab', 'compliance')->assertSet('tab', 'overview');
    config(['monitoring_policy.compliance' => true, 'monitoring_policy.min_agent' => '1.0.0']);
    $page->call('setTab', 'machines')->set('search', 'not-this-machine')->call('gotoPage', 2)
        ->call('setTab', 'compliance')->assertSee('fixture-page')
        ->assertViewHas('agents', fn ($rows) => $rows->currentPage() === 1 && $rows->first()->id === $agent->id)
        ->call('setTab', 'machines')->assertDontSee('fixture-page');
});

it('evaluates normalized reports without treating empty reported health lists as positive evidence', function () {
    config(['monitoring_policy.min_agent' => '1.2.3']);
    $agent = policyMachine('normalized', []);
    $report = policyReport();
    $report['health']['antivirus'] = [];
    $state = function (array $input) use ($agent) {
        app(AgentReports::class)->report($agent, $input, null);

        return (new FleetCompliance)->report(collect([$agent->refresh()]))['rows'][$agent->id]['state'];
    };
    expect($state($report))->toBe('unknown');
    $report['health']['antivirus'] = [['name' => 'fixture', 'enabled' => true, 'up_to_date' => true]];
    expect($state($report))->toBe('ok');
    $report['health']['antivirus'][0]['enabled'] = false;
    expect($state($report))->toBe('failed');
    $this->assertDatabaseCount('agent_commands', 0);
});
