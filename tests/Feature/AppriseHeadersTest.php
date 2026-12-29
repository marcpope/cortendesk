<?php

use App\Livewire\SettingsPage;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\NotificationDelivery;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\AppriseNotifications;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->page = Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->set('appriseEndpoint', 'https://proxy.test/base')
        ->set('appriseConfigKey', 'alerts');
    $this->headers = [['X-API-KEY', 'first-fixture'], ['X-Proxy-Auth', 'second:fixture']];
});

it('encrypts multiple write-only headers and uses them on the saved-settings test', function () {
    Http::fake();
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    $encrypted = Setting::get('apprise_headers');
    expect($encrypted)->not->toBeEmpty()->not->toContain('first-fixture', 'second:fixture')
        ->and(Crypt::decryptString($encrypted))->toContain('first-fixture', 'second:fixture');

    $this->page->call('sendTestNotification')->assertSet('appriseTestOk', true);
    Http::assertSent(fn ($request) => $request->url() === 'https://proxy.test/base/notify/alerts'
        && $request->hasHeader('X-API-KEY', 'first-fixture')
        && $request->hasHeader('X-Proxy-Auth', 'second:fixture')
        && ! str_contains($request->body(), 'first-fixture'));
});

it('rejects malformed, duplicate and reserved headers before changing settings', function () {
    $invalid = [
        [['X-API-Key', 'a'], ['x-api-key', 'b']],
        [['Bad Name', 'a']], [['X-Name:', 'a']], [["X-Name\n", 'a']], [['X_Forwarded_Host', 'a']],
        [['', 'a']], [['X-Test', '']], [['X-Test', '   ']], [['X-Test', ['nested']]],
        [['X-Test', "a\r\nMore: b"]], [['X-Test', "a\t"]], [['X-Test', "\0a"]], [['X-Test', "a\x7f"]],
        ['bad-row'], [['X-Test']], [['X-Test', 'a', 'ignored']],
        array_map(fn ($i) => ['X-Test-'.$i, str_repeat('a', 2048)], range(1, 4)),
        [['X-Test', str_repeat('a', 2049)]], [[str_repeat('X', 129), 'a']],
        array_map(fn ($i) => ['X-Test-'.$i, 'a'], range(1, 9)),
    ];
    foreach (['HoST', 'content-length', 'Content-Type', 'Transfer-Encoding', 'connection', 'TE',
        'Trailer', 'Upgrade', 'Proxy-Authorization', 'Cookie', 'Accept', 'Expect', 'X-Forwarded-Host',
        'Forwarded', 'X-Original-URL', 'X-HTTP-Method-Override', 'HTTP2-Settings', 'X-Forwarded', 'Max-Forwards'] as $name) {
        $invalid[] = [[$name, 'a']];
    }
    foreach ($invalid as $rows) {
        $this->page->call('save', $rows)->assertHasErrors('appriseHeadersSet')->assertSet('tab', 'notifications');
    }
    expect(Setting::get('apprise_headers'))->toBeNull()
        ->and(Setting::get('apprise_endpoint'))->toBeNull();
});

it('keeps a blank set, replaces the entire set, and clears only on explicit request', function () {
    Http::fake();
    $this->page->call('save', $this->headers)->assertSet('appriseHeadersSet', true);
    $encrypted = Setting::get('apprise_headers');
    $page = Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->assertSet('appriseHeadersSet', true)
        ->call('save', [['', '']])->assertHasNoErrors();
    expect(Setting::get('apprise_headers'))->toBe($encrypted);
    $page->set('appriseEndpoint', 'https://proxy.test/base')
        ->call('save', [['Authorization', 'Bearer rotated-fixture']])->assertHasNoErrors()
        ->call('sendTestNotification')->assertSet('appriseTestOk', true);
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer rotated-fixture')
        && ! $request->hasHeader('X-API-KEY') && ! $request->hasHeader('X-Proxy-Auth'));
    $page->set('appriseEndpoint', 'https://other.test')
        ->call('save', [], true)->assertHasNoErrors()->assertSet('appriseHeadersSet', false)
        ->call('sendTestNotification')->assertSet('appriseTestOk', true);
    Http::assertSent(fn ($request) => $request->url() === 'https://other.test/notify/alerts'
        && ! $request->hasHeader('Authorization') && ! $request->hasHeader('X-API-KEY'));
});

it('never silently transfers headers to another notify URL', function () {
    Http::fake();
    $this->page->call('save', $this->headers)->assertHasNoErrors()
        ->set('appriseEndpoint', 'https://other.test')->call('save')->assertHasErrors('appriseHeadersSet')
        ->set('appriseEndpoint', '')->set('appriseConfigKey', 'other')->call('save')->assertHasErrors('appriseHeadersSet')
        ->set('appriseConfigKey', '')->set('appriseMode', 'urls')->call('save')->assertHasErrors('appriseHeadersSet');
    expect(Crypt::decryptString(Setting::get('apprise_endpoint')))->toBe('https://proxy.test/base');
    // Direct changes (or racing saves) cannot bypass the check at send time.
    Setting::put('apprise_endpoint', Crypt::encryptString('https://other.test'));
    $this->page->call('sendTestNotification')->assertSet('appriseTestOk', false);
    Setting::put('apprise_headers', 'not-ciphertext');
    $this->page->call('sendTestNotification')->assertSet('appriseTestOk', false);
    Http::assertNothingSent();
});

it('requires a confirmed endpoint and rejects conflicting authentication or removal instructions', function () {
    $this->page->set('appriseEndpoint', 'https://user:demo@proxy.test')
        ->call('save', [['authorization', 'Bearer example']])->assertHasErrors('appriseHeadersSet')
        ->set('appriseEndpoint', 'https://proxy.test')->call('save', $this->headers, true)->assertHasErrors('appriseHeadersSet')
        ->call('save')->assertHasErrors('appriseHeadersSet');
    // Reloading abandons the rejected edit. A saved endpoint still needs confirmation.
    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->set('appriseEndpoint', 'https://proxy.test')->set('appriseConfigKey', 'alerts')
        ->call('save')->assertHasNoErrors()
        ->call('save', $this->headers)->assertHasErrors('appriseHeadersSet');
    expect(Setting::get('apprise_headers'))->toBeNull();
});

it('does not follow redirects with credentials', function () {
    Http::fakeSequence()->push('redirect', 307, ['Location' => 'https://elsewhere.test/'])->push('unexpected');
    $this->page->call('save', $this->headers)->call('sendTestNotification')->assertSet('appriseTestOk', false);
    Http::assertSentCount(1);
});

it('drops arbitrary proxy responses and uses current credentials on a scheduled retry in URLs mode', function () {
    Http::fakeSequence()->push('echo: first-fixture / second:fixture', 503)->push('ok');
    $this->page->set('appriseMode', 'urls')->set('appriseUrls', 'jsons://hooks.test/path')
        ->set('appriseEnabled', true)->set('appriseEvents.security_alarm', true)
        ->call('save', $this->headers)->assertHasNoErrors();
    $delivery = app(AppriseNotifications::class)->send('security.alarm', 'Alarm', 'Body', 'alarm:42');
    expect($delivery->error)->toContain('503')->not->toContain('first-fixture', 'second:fixture')
        ->and($delivery->body)->toBe('Body');
    $this->page->set('appriseEndpoint', 'https://proxy.test/base')
        ->call('save', [['X-API-KEY', 'rotated-fixture']])->assertHasNoErrors();
    $this->travel(2)->minutes();
    $this->artisan('cortendesk:check-device-notifications')->assertSuccessful();
    Http::assertSentInOrder([
        fn ($request) => $request->hasHeader('X-API-KEY', 'first-fixture') && $request->hasHeader('X-Proxy-Auth', 'second:fixture')
            && $request->url() === 'https://proxy.test/base/notify' && $request['urls'] === ['jsons://hooks.test/path'],
        fn ($request) => $request->hasHeader('X-API-KEY', 'rotated-fixture') && ! $request->hasHeader('X-Proxy-Auth'),
    ]);
    expect($delivery->refresh()->status)->toBe('sent')->and($delivery->attempts)->toBe(2);
});

it('never echoes arbitrary exception text in test results, logs, audits or history', function (string $exception) {
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    Http::fake(fn () => throw new $exception('proxy says first-fixture and second:fixture'));
    Log::spy();
    $this->page->call('sendTestNotification')->assertSet('appriseTestOk', false);
    expect(json_encode([$this->page->effects, $this->page->snapshot, NotificationDelivery::all(), ConsoleAudit::all()]))
        ->not->toContain('first-fixture', 'second:fixture');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), 'fixture'));
})->with([ConnectionException::class, RuntimeException::class]);

it('requires an explicit header retry after a failed save on another tab', function (bool $remove) {
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    $before = Setting::get('apprise_headers');
    $rows = $remove ? [['', '']] : [['X-API-KEY', 'replacement-fixture']];
    $this->page->set('tab', 'notifications')->set('appriseEndpoint', 'https://proxy.test/base')
        ->set('onlineWindow', 1)->call('save', $rows, $remove)
        ->assertHasErrors('onlineWindow')->assertSet('tab', 'server')->assertSet('appriseHeadersPending', true);
    expect(json_encode([$this->page->snapshot, $this->page->effects]))->not->toContain('replacement-fixture');

    $this->page->set('onlineWindow', 123)->call('save')->assertHasErrors('appriseHeadersSet')
        ->assertSet('saved', false)->assertSet('tab', 'notifications')
        ->assertSee(__('settings.apprise_headers_retry'))
        ->call('save', [['', '']])->assertHasErrors('appriseHeadersSet');
    expect(Setting::get('apprise_headers'))->toBe($before)
        ->and(Setting::get('online_window'))->not->toBe('123');

    $this->page->call('save', $rows, $remove)->assertHasNoErrors()->assertSet('saved', true)
        ->assertReturned(true)->assertSet('appriseHeadersPending', false)
        ->set('tab', 'server')->call('save')->assertHasNoErrors();
    expect(Setting::get('online_window'))->toBe('123');
    if ($remove) {
        expect(Setting::get('apprise_headers'))->toBe('');
    } else {
        expect(Crypt::decryptString(Setting::get('apprise_headers')))->toContain('replacement-fixture');
    }
})->with([false, true]);

it('rolls back the whole transport if a save fails midway', function () {
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    $before = Setting::query()->where('key', 'like', 'apprise_%')->pluck('value', 'key')->all();
    Setting::saved(function (Setting $setting) {
        if ($setting->key === 'apprise_urls') {
            throw new RuntimeException('Simulated settings write failure');
        }
    });
    $this->withoutExceptionHandling();
    expect(fn () => $this->page->set('appriseMode', 'urls')->set('appriseUrls', 'jsons://hooks.test/new')
        ->set('appriseEndpoint', 'https://other.test')->set('appriseConfigKey', 'other')
        ->call('save', [], true))->toThrow(RuntimeException::class, 'Simulated settings write failure');
    expect(Setting::query()->where('key', 'like', 'apprise_%')->pluck('value', 'key')->all() === $before)->toBeTrue();
});

it('rejects a stale settings form before it can combine credentials from different saves', function () {
    Http::fake();
    $other = Livewire::actingAs($this->admin)->test(SettingsPage::class);
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    $other->set('onlineWindow', 123)->set('appriseEndpoint', 'https://other.test')
        ->call('save', [['X-Token', 'stale-fixture']])->assertHasErrors('appriseHeadersSet')
        ->assertSee(__('messages.restore_reload'))->assertSet('saved', false);
    expect(Setting::get('online_window'))->not->toBe('123');
    app(AppriseNotifications::class)->test();
    Http::assertSent(fn ($request) => $request->url() === 'https://proxy.test/base/notify/alerts'
        && $request->hasHeader('X-API-KEY', 'first-fixture') && ! $request->hasHeader('X-Token'));
});

it('uses one transport snapshot even when a mode and credential change overlaps a send', function () {
    Http::fake();
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    // Replace the transport after the query has returned its rows, before PHP
    // builds the request. An additional lookup would leak the new destinations.
    $changed = false;
    DB::listen(function ($query) use (&$changed) {
        if (! $changed && in_array('apprise_headers', $query->bindings, true)) {
            $changed = true;
            DB::transaction(function () {
                Setting::put('apprise_headers', '');
                Setting::put('apprise_endpoint', Crypt::encryptString('https://other.test'));
                Setting::put('apprise_delivery_mode', 'urls');
                Setting::put('apprise_urls', Crypt::encryptString('["jsons://hooks.test/new"]'));
            });
        }
    });
    $client = app(AppriseNotifications::class);
    $client->test();
    $client->test();
    expect($changed)->toBeTrue();
    Http::assertSentInOrder([
        fn ($request) => $request->url() === 'https://proxy.test/base/notify/alerts'
            && $request->hasHeader('X-API-KEY', 'first-fixture') && ! isset($request['urls']),
        fn ($request) => $request->url() === 'https://other.test/notify'
            && ! $request->hasHeader('X-API-KEY') && $request['urls'] === ['jsons://hooks.test/new'],
    ]);
});

it('authorizes and delivers an alarm from one snapshot across a disabled rotation', function (bool $retry) {
    $responses = Http::fakeSequence();
    $this->page->set('appriseEnabled', true)->set('appriseEvents.security_alarm', true)
        ->call('save', $this->headers)->assertHasNoErrors();
    $client = app(AppriseNotifications::class);
    if ($retry) {
        $responses->push('', 503);
        expect($client->send('security.alarm', 'Alarm', 'Body')->retryPending())->toBeTrue();
        $this->travel(2)->minutes();
    }
    $responses->push('ok')->push('ok');

    // Rotate after the authorization query returns, before the request is built.
    $snapshotKeys = [];
    DB::listen(function ($query) use (&$snapshotKeys, $retry) {
        if ($snapshotKeys === [] && in_array('apprise_headers', $query->bindings, true)) {
            $snapshotKeys = $query->bindings;
            DB::transaction(function () use ($retry) {
                Setting::put($retry ? 'apprise_enabled' : 'apprise_event_security_alarm', '0');
                Setting::put('apprise_endpoint', Crypt::encryptString('https://disabled.test'));
                Setting::put('apprise_headers', '');
            });
        }
    });
    $delivery = $retry ? $client->forScheduler()->retryDue()->sole() : $client->send('security.alarm', 'Alarm', 'Body');
    expect($snapshotKeys)->toContain('apprise_enabled', 'apprise_event_security_alarm', 'apprise_endpoint')
        ->and($delivery->status)->toBe('sent');
    Http::assertSentCount($retry ? 2 : 1);
    Http::assertNotSent(fn ($request) => $request->url() !== 'https://proxy.test/base/notify/alerts'
        || ! $request->hasHeader('X-API-KEY', 'first-fixture'));

    expect($client->send('security.alarm', 'Next', 'Body', 'new-subject'))->toBeNull();
    $client->test();
    Http::assertSent(fn ($request) => $request->url() === 'https://disabled.test/notify/alerts'
        && $request['type'] === 'info' && ! $request->hasHeader('X-API-KEY'));
})->with(['ordinary event' => false, 'scheduled retry' => true]);

it('drops a due retry when its device is no longer authorized by the current transport scope', function () {
    Http::fakeSequence()->push('', 503)->push('unexpected');
    $this->page->set('appriseEnabled', true)->set('appriseEvents.device_offline', true)
        ->call('save', $this->headers)->assertHasNoErrors();
    $device = Device::create([
        'rustdesk_id' => '123', 'uuid' => 'scoped', 'status' => Device::STATUS_ACTIVE,
        'last_online_at' => now()->subHour(),
    ]);
    $client = app(AppriseNotifications::class);
    $delivery = $client->send('device.offline', 'Offline', 'Body', 'device:123', $device);
    expect($delivery->retryPending())->toBeTrue();
    $this->page->set('appriseScopes.device_offline', 'selected')->call('save')->assertHasNoErrors();
    $this->travel(2)->minutes();
    expect($client->forScheduler()->retryDue())->toBeEmpty()
        ->and($delivery->refresh()->body)->toBeNull()->and($delivery->next_retry_at)->toBeNull();
    Http::assertSentCount(1);
});

it('applies the same whitespace rules to URL binding, storage and sends for delegated settings managers', function () {
    Http::fake();
    $role = Role::create(['name' => 'Manager', 'permissions' => Role::normalizePermissions(['setting' => 'rw'])]);
    $manager = User::factory()->create(['role_id' => $role->id, 'is_admin' => false]);
    $page = Livewire::actingAs($manager)->test(SettingsPage::class)->set('tab', 'notifications')
        ->assertSeeHtml('data-apprise-header>')
        ->set('appriseEndpoint', ' https://proxy.test/base ')->set('appriseConfigKey', ' 0 ')
        ->set('appriseUrls', ' jsons://hooks.test/example ')
        ->call('save', [['X-Token', ' demo-fixture ']])->assertHasNoErrors();
    $before = Setting::query()->where('key', 'like', 'apprise_%')->pluck('value', 'key')->all();
    expect(Crypt::decryptString($before['apprise_headers']))->not->toContain(' demo-fixture ');
    $page->set('appriseEndpoint', '   ')->set('appriseConfigKey', " \t")->set('appriseUrls', " \n ")
        ->call('save', [['', '']])->assertHasNoErrors()->call('sendTestNotification')->assertSet('appriseTestOk', true);
    expect(Setting::query()->where('key', 'like', 'apprise_%')->pluck('value', 'key')->all() === $before)->toBeTrue();
    Http::assertSent(fn ($request) => $request->url() === 'https://proxy.test/base/notify/0'
        && $request->hasHeader('X-Token', 'demo-fixture'));
    $page->call('save', [], true)->assertHasNoErrors()->assertSet('appriseHeadersSet', false);
});

it('guards both forms and Maintenance against local header edits even without a Notifications submit', function () {
    $this->page->call('save', $this->headers)->assertHasNoErrors()->set('tab', 'maintenance');
    $html = $this->page->html(false);
    $guard = str($html)->after('guardSave(event) {')->before('event.preventDefault()');

    // Native form validation can skip submit entirely. Both checks belong in
    // the shared capture guard, not just in the Notifications submit handler.
    expect((string) $guard)->toContain('[data-apprise-header] input', 'input.value', '#clearAppriseHeaders:checked');
    expect($html)->toContain('x-on:submit.capture=', 'wire:click="save" x-on:click.capture="guardSave($event)"')
        ->not->toContain('wire:model="clearAppriseHeaders"');
});

it('keeps header inputs out of Livewire snapshots, including validation failures', function () {
    $this->page->set('tab', 'notifications')->assertSeeHtml('data-apprise-header>')
        ->set('onlineWindow', 1)->call('save', $this->headers)->assertHasErrors('onlineWindow');
    expect(json_encode([$this->page->snapshot, $this->page->effects]))->not->toContain('first-fixture', 'second:fixture');
    $this->page->set('onlineWindow', 60)->call('save', $this->headers)->assertHasNoErrors()
        ->assertSee(__('settings.apprise_headers_clear'));
    expect(json_encode([$this->page->snapshot, $this->page->effects]))->not->toContain('first-fixture', 'second:fixture');
    $this->page->call('save', [['Host', 'secret-fixture']])->assertHasErrors('appriseHeadersSet')->assertSet('saved', false);
    expect(json_encode([$this->page->snapshot, $this->page->effects]))->not->toContain('secret-fixture');
    $page = Livewire::actingAs($this->admin)->test(SettingsPage::class);
    expect($page->html(false))->not->toContain('first-fixture', 'second:fixture', Setting::get('apprise_headers'));
});

it('keeps the header editor and mutation out of reach for settings viewers', function () {
    $this->page->call('save', $this->headers)->assertHasNoErrors();
    $stored = Setting::get('apprise_headers');
    $role = Role::create(['name' => 'Viewer', 'permissions' => Role::normalizePermissions(['setting' => 'r'])]);
    $viewer = User::factory()->create(['role_id' => $role->id]);
    Livewire::actingAs($viewer)->test(SettingsPage::class)
        ->assertDontSeeHtml('data-apprise-header>')->assertDontSee('first-fixture')
        ->call('save', [], true)->assertForbidden();
    expect(Setting::get('apprise_headers'))->toBe($stored);
});
