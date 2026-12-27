<?php

/**
 * An API token acts as its owner: a delegated role's token reaches only what
 * that user reaches in the console, and loses what the role loses.
 */

use App\Livewire\ApiTokenManager;
use App\Models\AddressBook;
use App\Models\AddressBookRule;
use App\Models\ApiToken;
use App\Models\AuditConnection;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Livewire\Livewire;

function delegate(array $permissions): User
{
    $role = Role::create(['name' => 'role-'.uniqid(), 'permissions' => Role::normalizePermissions($permissions + ['token' => 'rw'])]);

    return User::factory()->create(['role_id' => $role->id]);
}

/** Headers for a token of $user carrying the same matrix as their role. */
function delegateHeaders(User $user): array
{
    [, $plain] = ApiToken::issue($user, 't-'.uniqid(), $user->role->permissions);

    return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
}

function ownedDevice(string $id, ?User $owner = null): Device
{
    return Device::create(['rustdesk_id' => $id, 'uuid' => 'uuid-'.$id, 'hostname' => 'h'.$id, 'user_id' => $owner?->id]);
}

it('lists and changes only the devices the owner can see', function () {
    $user = delegate(['device' => 'rw']);
    $mine = ownedDevice('111', $user);
    $other = ownedDevice('222', User::factory()->create());
    $headers = delegateHeaders($user);

    expect($this->getJson('/api/v1/devices', $headers)->assertOk()->json('data.*.rustdesk_id'))->toBe(['111']);
    $this->getJson("/api/v1/devices/{$mine->id}", $headers)->assertOk();
    $this->getJson("/api/v1/devices/{$other->id}", $headers)->assertNotFound();
    $this->postJson("/api/v1/devices/{$other->id}/disable", [], $headers)->assertNotFound();
    $this->deleteJson("/api/v1/devices/{$other->id}", [], $headers)->assertNotFound();
    $this->postJson("/api/v1/devices/{$other->id}/assign", ['user_id' => $user->id], $headers)->assertNotFound();

    expect($other->fresh())->not->toBeNull()->user_id->toBe($other->user_id);
});

it('may not touch administrators, role-holders or its own owner', function () {
    $user = delegate(['user' => 'rw']);
    $headers = delegateHeaders($user);
    $admin = User::factory()->admin()->create();
    $plain = User::factory()->create();

    foreach ([$admin, delegate(['user' => 'r']), $user] as $target) {
        // 422 is the older refusal to act on the token's own account.
        expect($this->postJson("/api/v1/users/{$target->id}/disable", [], $headers)->status())->toBeIn([403, 422])
            ->and($this->deleteJson("/api/v1/users/{$target->id}", [], $headers)->status())->toBeIn([403, 422]);
        expect($target->fresh()->is_active)->toBeTrue();
    }

    $this->postJson("/api/v1/users/{$plain->id}/disable", [], $headers)->assertOk();
});

it('may not create an administrator', function () {
    $headers = delegateHeaders(delegate(['user' => 'rw']));

    $this->postJson('/api/v1/users', ['username' => 'sneaky', 'password' => 'long-enough', 'is_admin' => true], $headers);

    expect(User::where('username', 'sneaky')->where('is_admin', true)->exists())->toBeFalse();
});

it('may not join its owner to a user group that opens more devices', function () {
    $user = delegate(['group' => 'rw']);
    $group = UserGroup::create(['name' => 'Everything']);

    $this->postJson("/api/v1/user-groups/{$group->id}/members", ['user_id' => $user->id], delegateHeaders($user))
        ->assertForbidden();
});

it('may not move a device it cannot see, or into a group it cannot see', function () {
    $user = delegate(['group' => 'rw', 'device' => 'rw']);
    $headers = delegateHeaders($user);
    $group = DeviceGroup::create(['name' => 'Servers']);
    ownedDevice('111', $user);
    ownedDevice('222', User::factory()->create());

    $this->postJson("/api/v1/device-groups/{$group->id}/members", ['rustdesk_id' => '222'], $headers)->assertNotFound();
    $this->postJson("/api/v1/device-groups/{$group->id}/members", ['rustdesk_id' => '111'], $headers)->assertForbidden();
});

it('reaches address books at the tier shared with its owner', function () {
    $user = delegate(['address_book' => 'rw']);
    $headers = delegateHeaders($user);
    $boss = User::factory()->admin()->create();
    $private = AddressBook::create(['name' => 'Private', 'owner_user_id' => $boss->id, 'is_personal' => false]);
    $readable = AddressBook::create(['name' => 'Readable', 'owner_user_id' => $boss->id, 'is_personal' => false]);
    $readable->rules()->create(['subject_type' => 'user', 'subject_id' => $user->id, 'permission' => AddressBookRule::PERM_READ]);

    expect($this->getJson('/api/v1/address-books', $headers)->assertOk()->json('data.*.name'))
        ->toContain('Readable')->not->toContain('Private');
    $this->getJson("/api/v1/address-books/{$private->id}/peers", $headers)->assertNotFound();
    $this->getJson("/api/v1/address-books/{$readable->id}/peers", $headers)->assertOk();
    $this->postJson("/api/v1/address-books/{$readable->id}/peers", ['rustdesk_id' => '5'], $headers)->assertForbidden();
    $this->postJson("/api/v1/address-books/{$readable->id}/rules", [
        'subject_type' => 'user', 'subject_id' => $user->id, 'permission' => AddressBookRule::PERM_FULL,
    ], $headers)->assertForbidden();
    $this->postJson('/api/v1/address-books', ['name' => 'Planted', 'owner_user_id' => $boss->id], $headers)->assertForbidden();
});

it('reads the logs of its own devices, and the console log only with Manage', function () {
    $user = delegate(['audit' => 'r']);
    $headers = delegateHeaders($user);
    ownedDevice('111', $user);
    ownedDevice('222', User::factory()->create());
    foreach (['111', '222'] as $id) {
        AuditConnection::create(['rustdesk_id' => $id, 'action' => 'new', 'conn_id' => 1]);
    }

    expect($this->getJson('/api/v1/audits/conn', $headers)->assertOk()->json('total'))->toBe(1);
    $this->getJson('/api/v1/audits/console', $headers)->assertForbidden();
    $this->getJson('/api/v1/audits/console', delegateHeaders(delegate(['audit' => 'rw'])))->assertOk();
});

it('loses what the role loses', function () {
    $user = delegate(['device' => 'rw']);
    $headers = delegateHeaders($user);
    $this->getJson('/api/v1/devices', $headers)->assertOk();

    $user->role->update(['permissions' => Role::normalizePermissions(['audit' => 'r', 'token' => 'rw'])]);
    app('auth')->forgetGuards();

    $this->getJson('/api/v1/devices', $headers)->assertForbidden()
        ->assertJsonPath('message', "Token owner lacks 'r' permission on 'device'.");
});

it('may not assign somebody else\'s device from the command line', function () {
    $user = delegate(['device' => 'rw']);
    $headers = delegateHeaders($user);
    $victim = User::factory()->create();
    $taken = ownedDevice('222', $victim);
    ownedDevice('333');

    $this->postJson('/api/devices/cli', ['id' => '222', 'uuid' => 'uuid-222', 'user_name' => $user->username], $headers)
        ->assertForbidden();
    expect($taken->fresh()->user_id)->toBe($victim->id);

    // Nobody's yet: only the machine itself, by its uuid.
    $this->postJson('/api/devices/cli', ['id' => '333', 'uuid' => 'wrong', 'user_name' => $user->username], $headers)
        ->assertForbidden();
    $this->postJson('/api/devices/cli', ['id' => '333', 'uuid' => 'uuid-333', 'user_name' => $user->username], $headers)
        ->assertOk();
});

it('shows and revokes only the owner\'s tokens to a delegated token manager', function () {
    $user = delegate(['token' => 'rw', 'device' => 'r']);
    [$foreign] = ApiToken::issue(User::factory()->admin()->create(), 'boss-token', ['device' => 'rw']);
    [$own] = ApiToken::issue($user, 'own-token', ['device' => 'r']);

    Livewire::actingAs($user)->test(ApiTokenManager::class)
        ->assertSee('own-token')->assertDontSee('boss-token')
        ->call('revoke', $foreign->id)
        ->call('revoke', $own->id);

    expect($foreign->fresh()->is_active)->toBeTrue()
        ->and($own->fresh()?->is_active)->not->toBeTrue();
});
