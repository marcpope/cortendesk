<?php

/**
 * An account on the first-boot password is held at the password form until it
 * has a new one, on the console and in the RustDesk client.
 */

use App\Models\ClientToken;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DockerSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(fn () => config(['cortendesk.force_password_change' => true]));

function defaultPasswordAdmin(): User
{
    test()->seed(DockerSeeder::class);

    return User::firstWhere('username', 'admin');
}

it('sends the first administrator to the password form and nowhere else', function () {
    $admin = defaultPasswordAdmin();
    expect($admin->must_change_password)->toBeTrue();

    $this->post(route('login.attempt'), ['username' => 'admin', 'password' => 'changeme']);
    $this->assertAuthenticatedAs($admin);

    foreach (['overview', 'devices', 'account', 'users', 'settings'] as $route) {
        $this->get(route($route))->assertRedirect(route('password.change'));
    }
    $this->getJson(route('devices'))->assertForbidden();
    $this->get(route('password.change'))->assertOk()->assertSee('still has the default password');
});

it('lets the account in once it has a new password, and ends its other sign-ins', function () {
    $admin = defaultPasswordAdmin();
    ClientToken::issue($admin, ['id' => '1', 'uuid' => 'u']);

    $this->actingAs($admin)->post(route('password.change.save'), [
        'password' => 'a-better-one', 'password_confirmation' => 'a-better-one',
    ])->assertRedirect(route('overview'));

    $admin->refresh();
    expect($admin->must_change_password)->toBeFalse()
        ->and(Hash::check('a-better-one', $admin->password))->toBeTrue()
        ->and(ClientToken::count())->toBe(0);

    $this->get(route('overview'))->assertOk();
});

it('does not take the default password again, a short one or a mistyped one', function (string $new, string $again) {
    $admin = defaultPasswordAdmin();

    $this->actingAs($admin)->post(route('password.change.save'), ['password' => $new, 'password_confirmation' => $again])
        ->assertSessionHasErrors('password');

    expect($admin->refresh()->must_change_password)->toBeTrue();
})->with([['changeme', 'changeme'], ['short', 'short'], ['long-enough', 'something-else']]);

it('refuses component calls while the password is due', function () {
    $admin = defaultPasswordAdmin();
    $this->actingAs($admin);
    $update = collect(app('router')->getRoutes())->first(fn ($r) => str_ends_with((string) $r->getName(), 'livewire.update'));

    $this->post('/'.$update->uri(), [], ['X-Livewire' => '1'])->assertForbidden();
});

it('catches an older account at sign-in', function () {
    $user = User::factory()->create(['username' => 'old', 'password' => 'changeme']);
    expect($user->refresh()->must_change_password)->toBeFalse();

    $this->post(route('login.attempt'), ['username' => 'old', 'password' => 'changeme']);

    $this->get(route('overview'))->assertRedirect(route('password.change'));
});

it('comes before two-factor enrollment', function () {
    Setting::put('two_factor_required', '1');
    $admin = defaultPasswordAdmin();

    $this->actingAs($admin)->get(route('overview'))->assertRedirect(route('password.change'));
    $this->get(route('password.change'))->assertOk();
});

it('turns the client away until the password is changed', function () {
    $admin = defaultPasswordAdmin();
    $body = ['username' => 'admin', 'password' => 'changeme', 'id' => '1', 'uuid' => 'u'];

    $this->postJson('/api/login', $body)->assertOk()
        ->assertJsonPath('error', fn ($e) => str_contains($e, 'needs a new password'));
    expect(ClientToken::count())->toBe(0);

    $admin->refresh()->update(['password' => 'a-better-one']);
    $this->postJson('/api/login', ['password' => 'a-better-one'] + $body)->assertOk()
        ->assertJsonPath('type', 'access_token');
});

it('leaves an account with its own password alone', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get(route('password.change'))->assertRedirect(route('overview'));
    $this->post(route('password.change.save'), ['password' => 'taken-over', 'password_confirmation' => 'taken-over'])
        ->assertRedirect(route('overview'));
    expect(Hash::check('taken-over', auth()->user()->refresh()->password))->toBeFalse();
});

it('flags existing administrators on upgrade', function () {
    $default = User::factory()->admin()->create(['password' => 'changeme']);
    $own = User::factory()->admin()->create();
    $migration = require database_path('migrations/2026_12_27_000010_add_must_change_password_to_users_table.php');

    $migration->down();
    $migration->up();

    expect($default->refresh()->must_change_password)->toBeTrue()
        ->and($own->refresh()->must_change_password)->toBeFalse();
});

it('can be switched off for a test stack', function () {
    config(['cortendesk.force_password_change' => false]);
    $admin = defaultPasswordAdmin();

    $this->actingAs($admin)->get(route('overview'))->assertOk();
});
