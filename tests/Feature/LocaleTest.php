<?php

use App\Console\Commands\LangCheck;
use App\Livewire\DeviceList;
use App\Mail\LoginVerificationCode;
use App\Mail\PasswordResetLink;
use App\Mail\TestMessage;
use App\Mail\UserInvitation;
use App\Models\Invitation;
use App\Models\User;
use Livewire\Livewire;

/*
 * Console language (#111): the user's saved choice, then the language menu's
 * session choice, then Accept-Language, then APP_LOCALE.
 */

it('follows Accept-Language for a guest, matching the primary language', function () {
    $this->get('/login', ['Accept-Language' => 'de-DE,de;q=0.9'])->assertOk()->assertSee('<html lang="de"', false);
    $this->get('/login', ['Accept-Language' => 'pt-BR'])->assertSee('<html lang="pt-BR"', false);
});

it('falls back to APP_LOCALE when the browser asks for nothing we have', function () {
    config(['app.locale' => 'hu']);
    $this->get('/login', ['Accept-Language' => 'sv-SE'])->assertSee('<html lang="hu"', false);
    config(['app.locale' => 'en']);
    $this->get('/login', ['Accept-Language' => 'sv-SE'])->assertSee('<html lang="en"', false);
});

it('offers Croatian and follows a Croatian browser locale', function () {
    $this->get('/login', ['Accept-Language' => 'hr-HR,hr;q=0.9'])
        ->assertOk()
        ->assertSee('<html lang="hr"', false)
        ->assertSee('Hrvatski')
        ->assertSee('Prijava');

    expect(LangCheck::pluralForms('hr'))->toBe(3);
});

it('lets the saved choice beat the browser, and remembers the menu choice', function () {
    $user = User::factory()->create(['locale' => 'fr']);
    $this->actingAs($user)->get('/account', ['Accept-Language' => 'de'])->assertSee('<html lang="fr"', false);

    $this->post('/locale', ['locale' => 'es'], ['Referer' => url('/account')])->assertRedirect(url('/account'));
    expect($user->fresh()->locale)->toBe('es');
});

it('refuses unknown languages and never redirects off the host', function () {
    $this->post('/locale', ['locale' => 'xx'])->assertSessionHasErrors('locale');
    $this->post('/locale', ['locale' => 'de'], ['Referer' => 'https://evil.example/phish'])
        ->assertRedirect(route('login'));
});

it('picks plural forms per language', function () {
    expect(LangCheck::pluralForms('zh_CN'))->toBe(1)
        ->and(LangCheck::pluralForms('pt_BR'))->toBe(2)
        ->and(LangCheck::pluralForms('ru'))->toBe(3)
        ->and(LangCheck::pluralForms('pl'))->toBe(3);

    app()->setLocale('ru');
    expect(trans_choice('common.count_devices', 1))->not->toBe(trans_choice('common.count_devices', 5));
})->skip(fn () => ! is_file(lang_path('ru/common.php')), 'Russian not written yet');

it('reads Ukrainian with one, few and many forms (#187)', function () {
    $this->get('/login', ['Accept-Language' => 'uk-UA,uk;q=0.9'])->assertSee('<html lang="uk"', false);

    app()->setLocale('uk');
    expect(array_map(fn ($n) => trans_choice('common.count_devices', $n), [1, 3, 5, 11, 21, 22]))
        ->toBe(['1 пристрій', '3 пристрої', '5 пристроїв', '11 пристроїв', '21 пристрій', '22 пристрої']);
});

it('keeps every catalog in step with English', function () {
    $this->artisan('lang:check')->assertSuccessful();
})->skip(fn () => count(glob(lang_path('*'), GLOB_ONLYDIR)) < count(User::LOCALES), 'catalogs still being written');

it('offers Turkish and follows a Turkish browser locale', function () {
    $this->get('/login', ['Accept-Language' => 'tr-TR,tr;q=0.9,en;q=0.8'])
        ->assertOk()
        ->assertSee('<html lang="tr"', false)
        ->assertSee('Türkçe')
        ->assertSee('Giriş yap');
});

it('remembers Turkish for guests and saves it for signed-in users', function () {
    $this->post('/locale', ['locale' => 'tr'])->assertSessionHas('locale', 'tr');
    $this->get('/login', ['Accept-Language' => 'en'])->assertSee('<html lang="tr"', false);

    $user = User::factory()->create(['locale' => 'en']);
    $this->actingAs($user)->post('/locale', ['locale' => 'tr'])->assertRedirect();
    expect($user->fresh()->locale)->toBe('tr');
    $this->get('/account', ['Accept-Language' => 'en'])->assertOk()->assertSee('Hesabım');
});

it('uses one Turkish plural form for zero, one and many', function (int $count) {
    app()->setLocale('tr');
    expect(LangCheck::pluralForms('tr'))->toBe(1)
        ->and(trans_choice('common.count_devices', $count))->toBe("$count cihaz")
        ->and(trans_choice('webclient.n_files', $count))->toBe("$count dosya")
        ->and(trans_choice('shares.max_viewers_short', $count))->toBe("En fazla $count izleyici");
})->with([0, 1, 2, 5, 21, 100]);

it('localizes validation field names and flash messages in Turkish', function () {
    app()->setLocale('tr');
    $validator = validator(['email' => 'invalid'], ['email' => 'email']);
    expect($validator->errors()->first('email'))->toBe('e-posta alanı geçerli bir e-posta adresi olmalıdır.')
        ->and(__('messages.devices_recycled', ['count' => 2]))->toBe('2 cihaz geri dönüşüm kutusuna taşındı.');
});

it('passes the complete Turkish catalog to the web client', function () {
    $user = User::factory()->create(['locale' => 'tr']);
    $this->actingAs($user)->get('/webclient')->assertOk()
        ->assertSee('<html lang="tr"', false)
        ->assertSee('<title>CortenDesk Web istemcisi</title>', false)
        ->assertViewHas('messages', fn (array $messages) => $messages === require lang_path('tr/webclient.php'));
});

it('renders Turkish email bodies, subjects and language metadata', function () {
    app()->setLocale('tr');
    $user = User::factory()->create();
    $invitation = new Invitation([
        'username' => 'ayilmaz',
        'expires_at' => now()->addDay(),
    ]);
    $mails = [
        [new TestMessage, 'test iletisi', 'E-posta ayarlarınız çalışıyor.'],
        [new LoginVerificationCode('123456', 'ayilmaz'), 'giriş kodunuz', 'Giriş kodunuz'],
        [new PasswordResetLink($user, 'https://example.test/reset', 60), 'parolanızı sıfırlayın', 'Parolanızı sıfırlayın'],
        [new UserInvitation($invitation, 'https://example.test/invite', 'Ayşe'), 'davet edildiniz', 'Daveti kabul et'],
    ];
    foreach ($mails as [$mail, $subject, $body]) {
        expect($mail->envelope()->subject)->toContain($subject);
        expect($mail->render())->toContain('<html lang="tr">', $body);
    }
});

it('uses translated field labels in the Turkish device editor', function () {
    $user = User::factory()->create(['is_admin' => true, 'locale' => 'tr']);
    app()->setLocale('tr');
    Livewire::actingAs($user)->test(DeviceList::class)
        ->call('create')
        ->call('save')
        ->assertHasErrors(['formRustdeskId' => 'required'])
        ->assertSee('RustDesk ID alanı zorunludur.')
        ->assertDontSee('form rustdesk id');
});
