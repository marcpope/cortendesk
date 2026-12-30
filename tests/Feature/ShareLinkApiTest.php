<?php

/**
 * Share links through the admin API (/api/v1/devices/{device}/shares): the
 * same links as the device page's Share screen card, owned by the token's
 * creator.
 */

use App\Models\ApiToken;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceShare;
use App\Models\DeviceShareSession;
use App\Models\User;

beforeEach(function () {
    config(['cortendesk.share_links' => true, 'cortendesk.server_secret' => 'share-api-secret']);
    $this->device = Device::create(['rustdesk_id' => '223456789', 'uuid' => 'sa-1', 'hostname' => 'pc']);
    $this->admin = User::factory()->admin()->create();
    [, $this->rw] = ApiToken::issue($this->admin, 'share-rw', ['device' => 'rw']);
    [, $this->ro] = ApiToken::issue($this->admin, 'share-ro', ['device' => 'r']);
});

function shareApi(string $plain): array
{
    return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
}

function createShareViaApi(string $plain, Device $device, array $body = ['label' => 'Vendor call'])
{
    return test()->postJson("/api/v1/devices/{$device->id}/shares", $body, shareApi($plain));
}

it('creates a link that opens the shared device, shown once and stored as a hash', function () {
    $res = createShareViaApi($this->rw, $this->device, ['label' => 'Vendor call', 'duration' => '8h', 'max_viewers' => 2])
        ->assertCreated()
        ->assertJsonPath('code', 0)
        ->assertJsonPath('data.label', 'Vendor call')
        ->assertJsonPath('data.max_viewers', 2)
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.created_by.id', $this->admin->id);

    $link = $res->json('data.link');
    expect($link)->toStartWith(route('share.show').'#');
    $token = substr($link, strpos($link, '#') + 1);

    $share = DeviceShare::sole();
    expect($share->token_hash)->toBe(DeviceShare::hashToken($token))
        ->and($share->user_id)->toBe($this->admin->id)
        ->and($share->expires_at->between(now()->addMinutes(479), now()->addMinutes(481)))->toBeTrue()
        ->and(DeviceShare::findUsableByToken($token)?->id)->toBe($share->id);

    $this->postJson('/s/start', ['token' => $token])->assertOk();

    expect(ConsoleAudit::where('action', 'device.share.create')->where('target_id', '223456789')->exists())->toBeTrue();
});

it('defaults to one viewer for one hour', function () {
    createShareViaApi($this->rw, $this->device)->assertCreated()->assertJsonPath('data.max_viewers', 1);

    expect(DeviceShare::sole()->expires_at->between(now()->addMinutes(59), now()->addMinutes(61)))->toBeTrue();
});

it('never returns the link again when listing', function () {
    createShareViaApi($this->rw, $this->device)->assertCreated();

    $this->getJson("/api/v1/devices/{$this->device->id}/shares", shareApi($this->ro))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonMissingPath('data.0.link')
        ->assertJsonMissingPath('data.0.token_hash');
});

it('needs device write access to create or end a link, and read access to list', function () {
    createShareViaApi($this->ro, $this->device)->assertForbidden();

    [, $none] = ApiToken::issue($this->admin, 'share-none', ['user' => 'r']);
    $this->getJson("/api/v1/devices/{$this->device->id}/shares", shareApi($none))->assertForbidden();

    createShareViaApi($this->rw, $this->device)->assertCreated();
    $share = DeviceShare::sole();
    $this->deleteJson("/api/v1/devices/{$this->device->id}/shares/{$share->id}", [], shareApi($this->ro))->assertForbidden();

    expect(DeviceShare::count())->toBe(1)->and($share->fresh()->revoked_at)->toBeNull();
});

it('validates the label, duration and viewer limit', function () {
    createShareViaApi($this->rw, $this->device, [])->assertUnprocessable();
    createShareViaApi($this->rw, $this->device, ['label' => 'x', 'duration' => '30d'])->assertUnprocessable();
    createShareViaApi($this->rw, $this->device, ['label' => 'x', 'max_viewers' => DeviceShare::MAX_VIEWERS + 1])->assertUnprocessable();
    createShareViaApi($this->rw, $this->device, ['label' => 'x', 'max_viewers' => 0])->assertUnprocessable();

    expect(DeviceShare::count())->toBe(0);
});

it('refuses a device the token owner cannot see', function () {
    $pending = Device::create(['rustdesk_id' => '223456790', 'uuid' => 'sa-2', 'hostname' => 'new', 'status' => Device::STATUS_PENDING]);

    createShareViaApi($this->rw, $pending)->assertUnprocessable()->assertJsonPath('code', 1);

    expect(DeviceShare::count())->toBe(0);
});

it('ends a link and its open sessions', function () {
    $token = substr(createShareViaApi($this->rw, $this->device)->json('data.link'), -64);
    $session = $this->postJson('/s/start', ['token' => $token])->assertOk()->json('session');
    $share = DeviceShare::sole();

    $this->deleteJson("/api/v1/devices/{$this->device->id}/shares/{$share->id}", [], shareApi($this->rw))
        ->assertOk()
        ->assertJsonPath('code', 0);

    expect($share->fresh()->revoked_at)->not->toBeNull()
        ->and(DeviceShareSession::whereNull('ended_at')->count())->toBe(0)
        ->and(DeviceShare::findUsableByToken($token))->toBeNull()
        ->and(ConsoleAudit::where('action', 'device.share.revoke')->count())->toBe(1);

    $this->postJson('/s/ping', ['token' => $token, 'session' => $session])->assertStatus(410);

    // Ending it again is harmless and not logged twice.
    $this->deleteJson("/api/v1/devices/{$this->device->id}/shares/{$share->id}", [], shareApi($this->rw))->assertOk();
    expect(ConsoleAudit::where('action', 'device.share.revoke')->count())->toBe(1);
});

it('does not end a link through another device', function () {
    $other = Device::create(['rustdesk_id' => '223456791', 'uuid' => 'sa-3', 'hostname' => 'other']);
    createShareViaApi($this->rw, $this->device)->assertCreated();
    $share = DeviceShare::sole();

    $this->deleteJson("/api/v1/devices/{$other->id}/shares/{$share->id}", [], shareApi($this->rw))->assertNotFound();

    expect($share->fresh()->revoked_at)->toBeNull();
});

it('stops working when the token owner loses access', function () {
    $token = substr(createShareViaApi($this->rw, $this->device)->json('data.link'), -64);
    $this->admin->update(['is_active' => false]);

    expect(DeviceShare::findUsableByToken($token))->toBeNull();
});

it('is off when share links are disabled', function () {
    config(['cortendesk.share_links' => false]);

    createShareViaApi($this->rw, $this->device)->assertNotFound();
    $this->getJson("/api/v1/devices/{$this->device->id}/shares", shareApi($this->ro))->assertNotFound();

    expect(DeviceShare::count())->toBe(0);
});
