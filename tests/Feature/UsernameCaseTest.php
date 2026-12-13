<?php

use App\Livewire\UserList;
use App\Models\User;
use Livewire\Livewire;

/*
 * Usernames sign in without regard to letter case on every database (#222).
 * MySQL and MariaDB compare them that way on their own; SQLite does not.
 */

it('signs in to the console with the username in another case', function () {
    $user = User::factory()->create(['username' => 'alice', 'password' => 'secret-password']);

    $this->post('/login', ['username' => 'Alice', 'password' => 'secret-password'])->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});

it('still refuses a wrong password whatever the case', function () {
    User::factory()->create(['username' => 'alice', 'password' => 'secret-password']);

    $this->post('/login', ['username' => 'ALICE', 'password' => 'wrong'])->assertSessionHasErrors('username');

    $this->assertGuest();
});

it('signs a RustDesk client in with the username in another case', function () {
    User::factory()->create(['username' => 'alice', 'password' => 'secret-password']);

    $this->postJson('/api/login', [
        'username' => 'ALICE',
        'password' => 'secret-password',
        'id' => '123456789',
        'uuid' => 'b64-uuid',
        'type' => 'account',
        'deviceInfo' => ['os' => 'windows', 'type' => 'client', 'name' => 'PC'],
    ])->assertOk()->assertJsonPath('user.name', 'alice');
});

it('refuses a new username that differs from another only in case', function () {
    User::factory()->create(['username' => 'alice']);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(UserList::class)
        ->call('create')
        ->set('username', 'Alice')
        ->set('password', 'secret-password')
        ->call('save')
        ->assertHasErrors('username');

    expect(User::usernameTaken('ALICE'))->toBeTrue()
        ->and(User::where('username', 'like', 'alice')->count())->toBe(1);
});

it('lets a user be renamed to another case of their own name', function () {
    $user = User::factory()->create(['username' => 'alice']);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(UserList::class)
        ->call('edit', $user->id)
        ->set('username', 'Alice')
        ->call('save')
        ->assertHasNoErrors();

    expect($user->fresh()->username)->toBe('Alice');
});
