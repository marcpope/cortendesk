<?php

use App\Livewire\DeviceList;
use App\Livewire\DeviceRemoteAccess;
use App\Models\AddressBook;
use App\Models\AuditConnection;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use App\Models\SelfServiceSession;
use App\Models\User;
use App\Services\CloudflareAccess;
use App\Services\SelfService;
use App\Support\AuditLogStream;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Tests\Support\FakeGraph;

/*
 * Self-service remote (/my, docs/self-service-remote.md): identity only from
 * a verified Cloudflare Access token, devices only by owner Entra object
 * ID + flag. Microsoft Graph is Tests\Support\FakeGraph.
 */

const SS_TEAM = 'testteam';
const SS_AUD = 'aud-0123456789abcdef';
const SS_PUBLIC = 'https://rd.example.org';
const SS_EMAIL = 'staff@example.org';
const SS_PEER = '123456789';
const SS_PASSWORD = 'Escrowed-Pa55';
const SS_SECRET = 'ss-test-secret';
const SS_OID = '11111111-1111-4111-8111-111111111111';
const SS_UPN = 'staff.upn@example.org';

/** The directory every test starts with. */
function ssDirectory(): array
{
    return [
        // Signs in to Access with mail; the console may know the UPN.
        FakeGraph::user(SS_OID, SS_UPN, SS_EMAIL, 'Staff Person', [
            'onPremisesSamAccountName' => 'staff',
            'proxyAddresses' => ['SMTP:'.SS_EMAIL, 'smtp:staff.alias@example.org'],
        ]),
        FakeGraph::user('22222222-2222-4222-8222-222222222222', 'other@example.org', 'other@example.org', 'Other Person'),
        FakeGraph::user('33333333-3333-4333-8333-333333333333', 'second@example.org', 'second@example.org', 'Second Owner'),
        FakeGraph::user('44444444-4444-4444-8444-444444444444', 'new@example.org', 'new@example.org', 'New Owner'),
        FakeGraph::user('55555555-5555-4555-8555-555555555555', 'someone@example.org', 'someone@example.org', 'Someone Else'),
        FakeGraph::user('66666666-6666-4666-8666-666666666666', 'third@example.org', 'third@example.org', 'Third Owner'),
        FakeGraph::user('77777777-7777-4777-8777-777777777777', 'jdoe@example.org', 'jane.doe@example.org', 'Jane Doe', ['onPremisesSamAccountName' => 'jdoe']),
        FakeGraph::user('88888888-8888-4888-8888-888888888888', 'gone@example.org', 'gone@example.org', 'Gone Person', ['accountEnabled' => false]),
        FakeGraph::user('99999999-9999-4999-8999-999999999999', 'guest_ext#EXT#@example.org', 'guest@partner.example', 'Guest Person', ['userType' => 'Guest']),
    ];
}

/** An RSA key pair: [private PEM, public JWK]. Generated once per kid. */
function ssKey(string $kid = 'kid-1'): array
{
    static $keys = [];
    if (! isset($keys[$kid])) {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $pem);
        $rsa = openssl_pkey_get_details($res)['rsa'];
        $keys[$kid] = [$pem, [
            'kid' => $kid, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]];
    }

    return $keys[$kid];
}

/** Serve these keys from the team's certs endpoint from now on; null: the endpoint is down. */
function ssCerts(?array $kids = ['kid-1']): void
{
    $GLOBALS['ss_cert_kids'] = $kids;
}

function ssFakeCerts(): void
{
    Http::fake(function ($request) {
        if (($graph = FakeGraph::respond($request)) !== null) {
            return $graph;
        }
        if ($request->url() === 'https://'.SS_TEAM.'.cloudflareaccess.com/cdn-cgi/access/get-identity') {
            $GLOBALS['ss_identity_asked'] = ($GLOBALS['ss_identity_asked'] ?? 0) + 1;
            $identity = $GLOBALS['ss_identity'] ?? null;
            $cookie = $request->header('Cookie')[0] ?? '';

            return $identity === null || ! str_starts_with($cookie, 'CF_Authorization=ey')
                ? Http::response(['err' => 'no'], 401)
                : Http::response($identity);
        }
        if ($request->url() !== 'https://'.SS_TEAM.'.cloudflareaccess.com/cdn-cgi/access/certs') {
            return Http::response('', 404);
        }
        $kids = $GLOBALS['ss_cert_kids'] ?? null;

        return $kids === null
            ? Http::response('down', 503)
            : Http::response(['keys' => array_map(fn ($kid) => ssKey($kid)[1], $kids)]);
    });
}

/** The object ID FakeGraph's directory has for this mail, UPN or alias, or null. */
function ssOidFor(?string $email): ?string
{
    foreach (ssDirectory() as $u) {
        $names = array_map('strtolower', array_merge([$u['userPrincipalName'], (string) $u['mail']], array_map(fn ($p) => substr($p, 5), $u['proxyAddresses'])));
        if ($email !== null && in_array(strtolower($email), $names, true)) {
            return $u['id'];
        }
    }

    return null;
}

/**
 * A Cloudflare Access application token; $claims override the defaults. Like
 * Access with `oid` among the identity provider's OIDC claims, it carries the
 * person's object ID in `custom` (pass 'custom' => null for a token without).
 */
function ssJwt(array $claims = [], string $kid = 'kid-1', ?string $signWithKid = null): string
{
    if (! array_key_exists('custom', $claims) && ($oid = ssOidFor($claims['email'] ?? SS_EMAIL)) !== null) {
        $claims['custom'] = ['oid' => $oid];
    }
    $payload = array_filter($claims + [
        'aud' => [SS_AUD],
        'email' => SS_EMAIL,
        'exp' => time() + 3600,
        'iat' => time() - 10,
        'nbf' => time() - 10,
        'iss' => 'https://'.SS_TEAM.'.cloudflareaccess.com',
        'type' => 'app',
        'sub' => 'user-uuid',
    ], fn ($v) => $v !== null);

    return JWT::encode($payload, ssKey($signWithKid ?? $kid)[0], 'RS256', $kid);
}

function ssHeaders(?string $jwt = null): array
{
    return ['Cf-Access-Jwt-Assertion' => $jwt ?? ssJwt(), 'Origin' => SS_PUBLIC, 'Cf-IPCountry' => 'MV'];
}

function ssStart(?string $jwt = null, string $device = SS_PEER)
{
    return test()->withHeaders(ssHeaders($jwt))->postJson('/my/start', ['device' => $device]);
}

function ssPing(string $session, ?string $jwt = null)
{
    return test()->withHeaders(ssHeaders($jwt))->postJson('/my/ping', ['session' => $session]);
}

/** Give a device these owners (by mail or UPN, resolved in FakeGraph) and turn remote access on. */
function ssOwn(Device $device, string ...$emails): Device
{
    $device->remoteOwners()->delete();
    foreach ($emails as $email) {
        DeviceRemoteOwner::create(['device_id' => $device->id, 'email' => $email, 'entra_oid' => FakeGraph::oid($email)]);
    }
    $device->forceFill(['remote_enabled' => true])->save();

    return $device->fresh();
}

function ssDenied(): array
{
    return ConsoleAudit::where('action', 'self_service.denied')->pluck('summary')->all();
}

beforeEach(function () {
    config([
        'cortendesk.self_service.enabled' => true,
        'cortendesk.self_service.access_team' => SS_TEAM,
        'cortendesk.self_service.access_aud' => SS_AUD,
        'cortendesk.self_service.public_url' => SS_PUBLIC,
        'cortendesk.self_service.max_minutes' => 480,
        'cortendesk.server_secret' => SS_SECRET,
    ]);
    ssCerts();
    $GLOBALS['ss_identity'] = null;
    $GLOBALS['ss_identity_asked'] = 0;
    FakeGraph::reset(ssDirectory());
    FakeGraph::signIn(); // the console admin signed in with SSO
    ssFakeCerts();
    $this->admin = User::factory()->admin()->create();
    $this->device = Device::create(['rustdesk_id' => SS_PEER, 'uuid' => 'u-1', 'hostname' => 'office-pc']);
    ssOwn($this->device, SS_EMAIL);
    $book = AddressBook::create(['name' => 'Fleet', 'owner_user_id' => $this->admin->id, 'is_personal' => false]);
    $book->entries()->create(['rustdesk_id' => SS_PEER, 'alias' => 'Office', 'password_enc' => Crypt::encryptString(SS_PASSWORD)]);
});

// --- feature flag ---------------------------------------------------------

it('is not there at all when the feature is off', function () {
    config(['cortendesk.self_service.enabled' => false]);

    $this->withHeaders(ssHeaders())->get('/my')->assertNotFound();
    ssStart()->assertNotFound();
    ssPing('x')->assertNotFound();
    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 's', 'session' => 'x'])->assertNotFound();
});

it('refuses everything when Access is not configured', function () {
    config(['cortendesk.self_service.access_aud' => '']);
    ssStart()->assertForbidden();

    config(['cortendesk.self_service.access_aud' => SS_AUD, 'cortendesk.self_service.access_team' => 'evil.com/x']);
    ssStart()->assertForbidden();

    config(['cortendesk.self_service.access_team' => SS_TEAM, 'cortendesk.self_service.public_url' => '']);
    ssStart()->assertForbidden();
});

// --- identity -------------------------------------------------------------

it('refuses a request without the Access token', function () {
    $this->withHeaders(['Origin' => SS_PUBLIC])->postJson('/my/start', ['device' => SS_PEER])->assertForbidden();
    $this->get('/my')->assertForbidden()->assertSee('Access denied');
    expect(implode("\n", ssDenied()))->toContain('missing_token');
    expect(SelfServiceSession::count())->toBe(0);
});

it('never trusts the email header or the Access cookie on their own', function () {
    $this->withHeaders(['Cf-Access-Authenticated-User-Email' => SS_EMAIL, 'Origin' => SS_PUBLIC])
        ->withCookie('CF_Authorization', ssJwt())
        ->postJson('/my/start', ['device' => SS_PEER])
        ->assertForbidden();
    expect(SelfServiceSession::count())->toBe(0);
});

it('refuses a token signed with another key under a real key id', function () {
    ssStart(ssJwt(kid: 'kid-1', signWithKid: 'forger'))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('bad_signature');
});

it('refuses a token with a key id the team does not publish', function () {
    ssStart(ssJwt(kid: 'forger'))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('unknown_key');
});

it('refuses the wrong audience', function () {
    ssStart(ssJwt(['aud' => ['some-other-app']]))->assertForbidden();
    ssStart(ssJwt(['aud' => 'some-other-app']))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('wrong_audience');
});

it('refuses the wrong issuer', function () {
    ssStart(ssJwt(['iss' => 'https://other.cloudflareaccess.com']))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('wrong_issuer');
});

it('refuses an expired token, a token not yet valid and one that never expires', function () {
    ssStart(ssJwt(['exp' => time() - 120]))->assertForbidden();
    ssStart(ssJwt(['nbf' => time() + 600]))->assertForbidden();
    ssStart(ssJwt(['exp' => null]))->assertForbidden();
    $log = implode("\n", ssDenied());
    expect($log)->toContain('expired')->toContain('not_yet_valid')->toContain('no_expiry');
});

it('refuses unsigned and HMAC tokens', function () {
    $claims = ['aud' => [SS_AUD], 'email' => SS_EMAIL, 'exp' => time() + 600, 'iss' => 'https://'.SS_TEAM.'.cloudflareaccess.com'];
    $none = JWT::urlsafeB64Encode(json_encode(['alg' => 'none', 'kid' => 'kid-1'])).'.'.JWT::urlsafeB64Encode(json_encode($claims)).'.';
    ssStart($none)->assertForbidden();
    // HS256 keyed with the public key's modulus: the classic confusion attack.
    ssStart(JWT::encode($claims, ssKey()[1]['n'], 'HS256', 'kid-1'))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('bad_algorithm');
});

it('refuses a service token, which has no email', function () {
    ssStart(ssJwt(['email' => null, 'common_name' => 'svc.access']))->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('no_email');
});

it('refuses a POST from another origin or not as JSON', function () {
    $this->withHeaders(['Cf-Access-Jwt-Assertion' => ssJwt(), 'Origin' => 'https://evil.example'])
        ->postJson('/my/start', ['device' => SS_PEER])->assertForbidden();
    $this->withHeaders(['Cf-Access-Jwt-Assertion' => ssJwt()])
        ->postJson('/my/start', ['device' => SS_PEER])->assertForbidden();
    $this->withHeaders(ssHeaders())->post('/my/start', ['device' => SS_PEER])->assertForbidden();
    expect(SelfServiceSession::count())->toBe(0);
});

it('fails closed when the certs endpoint is down', function () {
    ssCerts(null);
    ssStart()->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('unknown_key');
});

it('follows key rotation', function () {
    ssStart()->assertOk();
    ssCerts(['kid-1', 'kid-2']);
    $this->travel(CloudflareAccess::REFRESH_SECONDS + 1)->seconds();
    ssStart(ssJwt(kid: 'kid-2'))->assertOk();
});

// --- devices --------------------------------------------------------------

it('connects straight to the only device, with no cookie', function () {
    $response = $this->withHeaders(ssHeaders())->get('/my')->assertOk()->assertSee(SS_PEER)->assertSee('/my/start');
    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY');
});

it('lists several devices with their status', function () {
    $second = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']);
    ssOwn($second, SS_EMAIL)->forceFill(['last_online_at' => now()])->save();

    $this->withHeaders(ssHeaders())->get('/my')->assertOk()
        ->assertSee('office-pc')->assertSee('laptop')->assertSee('Online')->assertSee('Offline')
        ->assertSee('/my?d=555666777', false);
    $this->withHeaders(ssHeaders())->get('/my?d=555666777')->assertOk()->assertSee('/my/start');
});

it('says when no PC is assigned and logs it', function () {
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'someone@example.org'])))->get('/my')
        ->assertOk()->assertSee('No PC assigned');
    expect(implode("\n", ssDenied()))->toContain('no_devices');
});

it('matches the owner email case-insensitively', function () {
    ssStart(ssJwt(['email' => 'Staff@Example.ORG']))->assertOk();
});

it('refuses someone else\'s device', function () {
    ssStart(ssJwt(['email' => 'other@example.org']))->assertForbidden();
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'other@example.org'])))->get('/my?d='.SS_PEER)->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('not_owner');
    expect(SelfServiceSession::count())->toBe(0);
});

it('refuses a device with remote access off, pending or deleted', function () {
    $this->device->forceFill(['remote_enabled' => false])->save();
    ssStart()->assertForbidden();
    $this->device->forceFill(['remote_enabled' => true, 'status' => Device::STATUS_PENDING])->save();
    ssStart()->assertForbidden();
    $this->device->forceFill(['status' => Device::STATUS_ACTIVE])->save();
    $this->device->delete();
    ssStart()->assertForbidden();
    $log = implode("\n", ssDenied());
    expect($log)->toContain('remote_disabled')->toContain('device_not_approved')->toContain('unknown_device');
});

it('refuses a device with no escrowed password', function () {
    $other = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']);
    ssOwn($other, SS_EMAIL);

    ssStart(device: '555666777')->assertStatus(409);
    expect(implode("\n", ssDenied()))->toContain('no_escrowed_password');
});

// --- sessions -------------------------------------------------------------

it('starts an unattended session on the public address', function () {
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);

    $start = ssStart()->assertOk()
        ->assertJsonPath('client.peerId', SS_PEER)
        ->assertJsonPath('client.wsIdUrl', 'wss://rd.example.org/ws/id')
        ->assertJsonPath('client.wsRelayUrl', 'wss://rd.example.org/ws/relay')
        ->assertJsonPath('client.myName', SS_EMAIL);
    $session = SelfServiceSession::sole();
    expect($start->json('client.myId'))->toBe('web-self-'.$session->id)
        ->and($session->email)->toBe(SS_EMAIL)
        ->and($session->country)->toBe('MV')
        ->and($session->key_hash)->toBe(hash('sha256', $start->json('session')))
        ->and((int) round($session->started_at->diffInMinutes($session->expires_at)))->toBe(480);

    // The ID-server ticket is bound to this device and this client id.
    $ticket = $start->json('client.signalToken');
    [$signed, $sig] = [substr($ticket, 0, strrpos($ticket, '.')), substr($ticket, strrpos($ticket, '.') + 1)];
    expect(hash_equals(hash_hmac('sha256', $signed, SS_SECRET), $sig))->toBeTrue();
    [$prefix, , $target, $subject] = explode('.', $signed);
    expect([$prefix, $target, $subject])->toBe(['cdw2', SS_PEER, 'web-self-'.$session->id]);

    // The device password, as h1 for the device's salt, never the password.
    $pw = $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 'Zx8pQ2', 'session' => $start->json('session')])
        ->assertOk()->assertExactJson(['hash' => hash('sha256', SS_PASSWORD.'Zx8pQ2')]);
    expect($pw->getContent())->not->toContain(SS_PASSWORD);

    $lines = array_map(fn ($l) => json_decode($l, true), array_values(array_filter(explode("\n", (string) file_get_contents($file)))));
    $connect = collect($lines)->firstWhere('event', 'self_service.connect');
    expect($connect)->toMatchArray(['source' => 'self_service', 'email' => SS_EMAIL, 'device' => SS_PEER, 'device_name' => 'office-pc', 'country' => 'MV'])
        ->and(collect($lines)->firstWhere('event', 'self_service.password'))->not->toBeNull()
        // One line per event: the console-row copy is not written twice.
        ->and(collect($lines)->where('source', 'console')->where('event', 'self_service.connect')->count())->toBe(0)
        ->and(implode("\n", array_map('json_encode', $lines)))->not->toContain(SS_PASSWORD);
});

it('hands out the password only for the session\'s own device and person', function () {
    $session = ssStart()->json('session');

    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => '987654321', 'salt' => 's', 'session' => $session])->assertNotFound();
    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 's', 'session' => 'wrong'])->assertStatus(410);
    $this->withHeaders(ssHeaders(ssJwt(['email' => 'other@example.org'])))
        ->postJson('/my/password', ['id' => SS_PEER, 'salt' => 's', 'session' => $session])->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('identity_changed');
});

it('keeps one session per person and device', function () {
    $first = ssStart()->json('session');
    ssStart()->assertOk();

    expect(SelfServiceSession::whereNull('ended_at')->count())->toBe(1);
    ssPing($first)->assertStatus(410);
    expect(SelfServiceSession::orderBy('id')->first()->end_reason)->toBe('replaced');
});

it('re-checks everything on each ping and cuts the live connection', function () {
    $session = ssStart()->json('session');
    $row = SelfServiceSession::sole();
    ssPing($session)->assertOk()->assertJsonPath('ok', true);

    $conn = AuditConnection::create(['action' => 'new', 'conn_id' => 42, 'rustdesk_id' => SS_PEER, 'from_peer' => 'web-self-'.$row->id]);
    $this->device->forceFill(['remote_enabled' => false])->save();

    ssPing($session)->assertStatus(410);
    expect($row->fresh()->end_reason)->toBe('remote_disabled')
        ->and($conn->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and(AuditConnection::pendingDisconnectsFor(SS_PEER))->toBe([42])
        ->and(ConsoleAudit::where('action', 'self_service.end')->count())->toBe(1);
});

it('ends a session when the owner changes', function () {
    $session = ssStart()->json('session');
    ssOwn($this->device, 'new@example.org');

    ssPing($session)->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('not_owner');
});

it('ends a session whose Access token stops verifying', function () {
    $session = ssStart()->json('session');

    ssPing($session, ssJwt(['exp' => time() - 120]))->assertForbidden();
    ssPing($session, ssJwt(['aud' => ['other']]))->assertForbidden();
    expect(SelfServiceSession::sole()->ended_at)->toBeNull();

    // The page stops getting answers; the sweep cuts it.
    $this->travel(SelfServiceSession::LIVE_SECONDS + 1)->seconds();
    expect(SelfService::sweep())->toBe(1)
        ->and(SelfServiceSession::sole()->end_reason)->toBe('no_ping');
});

it('ends a session after its maximum length', function () {
    config(['cortendesk.self_service.max_minutes' => 60]);
    $session = ssStart()->json('session');

    $this->travel(30)->minutes();
    ssPing($session)->assertOk();
    $this->travel(31)->minutes();
    ssPing($session)->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('max_duration');
});

it('ends a session when the feature is switched off', function () {
    $session = ssStart()->json('session');
    config(['cortendesk.self_service.enabled' => false]);

    ssPing($session)->assertNotFound();
    $this->travel(SelfServiceSession::LIVE_SECONDS + 1)->seconds();
    $this->artisan('cortendesk:self-service-sweep')->assertSuccessful();
    expect(SelfServiceSession::sole()->ended_at)->not->toBeNull();
});

it('ends the session when the page closes', function () {
    $session = ssStart()->json('session');
    $this->withHeaders(ssHeaders())->postJson('/my/end', ['session' => $session])->assertOk();
    expect(SelfServiceSession::sole()->end_reason)->toBe('closed');
});

it('keeps one session per device: another owner sees it in use', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    $second = ssJwt(['email' => 'second@example.org']);
    $first = ssStart()->assertOk()->json('session');

    ssStart($second)->assertStatus(409)->assertJsonPath('reason', 'in_use')
        ->assertJsonPath('error', 'This PC is in use by '.SS_EMAIL.'. Try again when they disconnect.');
    $this->withHeaders(ssHeaders($second))->get('/my')->assertOk()->assertSee('In use by '.SS_EMAIL)
        ->assertDontSee('/my/start');
    $this->withHeaders(ssHeaders($second))->get('/my?d='.SS_PEER)->assertStatus(409)->assertSee('in use by '.SS_EMAIL);
    expect(implode("\n", ssDenied()))->toContain('in_use')
        ->and(SelfServiceSession::count())->toBe(1);

    // The same person reconnecting replaces their own session.
    ssStart()->assertOk();
    expect(SelfServiceSession::whereNull('ended_at')->count())->toBe(1);

    // Once they leave, the other owner gets in.
    SelfServiceSession::whereNull('ended_at')->get()->each(fn ($s) => SelfService::end($s, 'closed'));
    ssStart($second)->assertOk();
    ssPing($first)->assertStatus(410);
});

it('shows an in-use PC in the list without a link', function () {
    $laptop = ssOwn(Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop']), 'second@example.org', SS_EMAIL);
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    ssStart(ssJwt(['email' => 'second@example.org']))->assertOk();

    $this->withHeaders(ssHeaders())->get('/my')->assertOk()
        ->assertSee('In use by second@example.org')
        ->assertDontSee('/my?d='.SS_PEER, false)
        ->assertSee('/my?d='.$laptop->rustdesk_id, false);
});

it('lets a stale session of another owner go once it stops pinging', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    $first = ssStart()->assertOk()->json('session');
    $this->travel(SelfServiceSession::LIVE_SECONDS + 1)->seconds();

    ssStart(ssJwt(['email' => 'second@example.org']))->assertOk();
    // The stale page cannot come back alongside the new session.
    ssPing($first)->assertStatus(410);
    expect(SelfServiceSession::whereNull('ended_at')->pluck('email')->all())->toBe(['second@example.org']);
});

// --- Entra object ID --------------------------------------------------------

it('matches the owner by object ID whatever email the person signs in with', function () {
    // Owner stored from the UPN; Access says mail, UPN or an alias: the oid claim is the same.
    ssOwn($this->device, SS_UPN);
    foreach (['Staff@Example.ORG', SS_UPN, 'staff.alias@example.org'] as $email) {
        ssStart(ssJwt(['email' => $email]))->assertOk();
        SelfServiceSession::query()->whereNull('ended_at')->each(fn ($s) => SelfService::end($s, 'closed'));
    }

    expect(SelfServiceSession::query()->pluck('entra_oid')->unique()->values()->all())->toBe([SS_OID])
        ->and(SelfServiceSession::query()->orderBy('id')->pluck('email')->all())
        ->toBe([SS_EMAIL, SS_UPN, 'staff.alias@example.org'])
        ->and(FakeGraph::$requests)->toBe([]); // /my never calls Graph
});

it('takes the object ID from the custom claims, case-insensitive, also as a list', function () {
    ssStart(ssJwt(['email' => 'someone-new@example.org', 'custom' => ['oid' => strtoupper(SS_OID)]]))->assertOk();
    SelfServiceSession::query()->each(fn ($s) => SelfService::end($s, 'closed'));
    ssStart(ssJwt(['email' => 'someone-new@example.org', 'custom' => ['oid' => [SS_OID]]]))->assertOk();
    expect(SelfServiceSession::query()->pluck('entra_oid')->unique()->values()->all())->toBe([SS_OID])
        ->and($GLOBALS['ss_identity_asked'])->toBe(0);
});

it('asks get-identity when the token has no object ID, with the same token', function () {
    $GLOBALS['ss_identity'] = ['email' => SS_EMAIL, 'oidc_fields' => ['oid' => SS_OID], 'idp' => ['type' => 'azureAD']];
    $jwt = ssJwt(['custom' => null]);

    ssStart($jwt)->assertOk();
    ssStart($jwt)->assertOk(); // cached for this token
    expect(SelfServiceSession::query()->latest('id')->value('entra_oid'))->toBe(SS_OID)
        ->and($GLOBALS['ss_identity_asked'])->toBe(1);

    // The custom form of the answer too.
    $GLOBALS['ss_identity'] = ['email' => SS_EMAIL, 'custom' => ['oid' => SS_OID]];
    ssStart(ssJwt(['custom' => null, 'iat' => time() - 5]))->assertOk();
    expect($GLOBALS['ss_identity_asked'])->toBe(2);
});

it('refuses a token without an object ID, audited as missing_oid', function (?array $identity) {
    $GLOBALS['ss_identity'] = $identity;
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);

    ssStart(ssJwt(['custom' => null]))->assertForbidden()->assertJsonPath('reason', 'missing_oid');
    $this->withHeaders(ssHeaders(ssJwt(['custom' => ['oid' => 'not-a-uuid']])))->get('/my')
        ->assertForbidden()->assertSee('did not say who you are');

    expect(SelfServiceSession::count())->toBe(0)
        ->and(implode("\n", ssDenied()))->toContain('missing_oid');
    $denied = collect(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($file)))))
        ->firstWhere('event', 'self_service.denied');
    expect($denied)->toMatchArray(['email' => SS_EMAIL, 'reason' => 'missing_oid'])->not->toHaveKey('oid');
})->with([
    'get-identity refuses' => [null],
    'get-identity has no oid' => [['email' => SS_EMAIL, 'idp' => ['type' => 'azureAD']]],
    'get-identity is someone else' => [['email' => 'other@example.org', 'custom' => ['oid' => SS_OID]]],
]);

it('puts the object ID on every audit line', function () {
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);

    $session = ssStart()->json('session');
    $this->withHeaders(ssHeaders())->postJson('/my/end', ['session' => $session])->assertOk();

    $lines = collect(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($file)))))
        ->where('source', 'self_service');
    expect($lines->pluck('event')->all())->toContain('self_service.connect', 'self_service.end')
        ->and($lines->pluck('oid')->unique()->values()->all())->toBe([SS_OID])
        ->and($lines->pluck('email')->unique()->values()->all())->toBe([SS_EMAIL])
        ->and($lines->pluck('device_name')->unique()->values()->all())->toBe(['office-pc'])
        ->and(ConsoleAudit::where('action', 'self_service.connect')->value('summary'))->toContain('[oid '.SS_OID.']')
        ->and(ConsoleAudit::where('action', 'self_service.connect')->value('summary'))->toContain('office-pc (ID '.SS_PEER.')');
});

it('names the PC by hostname, else alias, else the RustDesk ID', function (?string $hostname, ?string $alias, string $expected) {
    $this->device->update(['hostname' => $hostname, 'alias' => $alias]);
    $file = tempnam(sys_get_temp_dir(), 'audit');
    config(['cortendesk.audit_log' => true, 'logging.channels.cortendesk_audit.handler_with.stream' => $file]);
    Log::forgetChannel(AuditLogStream::CHANNEL);

    $session = ssStart()->json('session');
    $this->withHeaders(ssHeaders())->postJson('/my/password', ['id' => SS_PEER, 'salt' => 'Zx8pQ2', 'session' => $session])->assertOk();
    $this->withHeaders(ssHeaders())->postJson('/my/end', ['session' => $session])->assertOk();

    $lines = collect(array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($file)))))
        ->where('source', 'self_service');
    expect($lines->pluck('event')->all())->toContain('self_service.connect', 'self_service.password', 'self_service.end')
        ->and($lines->pluck('device')->unique()->values()->all())->toBe([SS_PEER])
        ->and($lines->pluck('device_name')->unique()->values()->all())->toBe([$expected]);
})->with([
    'hostname wins over alias' => ['office-pc', 'Reception', 'office-pc'],
    'alias when no hostname' => ['', 'Reception', 'Reception'],
    'RustDesk ID when neither' => [null, null, SS_PEER],
]);

it('ends a session when another person signs in on the same page', function () {
    $session = ssStart()->json('session');
    // Same email text is not enough: the object ID must be the same.
    ssPing($session, ssJwt(['custom' => ['oid' => '22222222-2222-4222-8222-222222222222']]))->assertStatus(410);
    expect(SelfServiceSession::sole()->end_reason)->toBe('identity_changed');
});

it('grants nothing to an owner row without an object ID', function () {
    $this->device->remoteOwners()->update(['entra_oid' => null]);
    ssStart()->assertForbidden();
    expect(implode("\n", ssDenied()))->toContain('not_owner');
});

it('looks people up with the admin\'s own delegated token', function () {
    \App\Services\EntraDirectory::forget();
    $directory = app(\App\Services\EntraDirectory::class);
    expect(fn () => $directory->find(SS_UPN))->toThrow(\App\Services\EntraSignInRequired::class);

    FakeGraph::signIn();
    expect($directory->find(SS_UPN)['oid'])->toBe(SS_OID)
        ->and($directory->find(strtoupper(SS_EMAIL))['oid'])->toBe(SS_OID)
        ->and($directory->find('staff.alias@example.org')['oid'])->toBe(SS_OID)
        ->and($directory->find(SS_OID)['upn'])->toBe(SS_UPN)
        ->and($directory->find('nobody@example.org'))->toBeNull()
        ->and($directory->find("o'brien@example.org"))->toBeNull();
    expect(collect(FakeGraph::$requests)->contains(fn ($u) => str_contains($u, rawurlencode("'o''brien@example.org'"))))->toBeTrue()
        // Kept encrypted, never as the bare token.
        ->and(json_encode(session()->all()))->not->toContain(FakeGraph::TOKEN);

    // Expired, or refused by Graph: sign in again.
    FakeGraph::signIn(30);
    expect(fn () => $directory->find(SS_UPN))->toThrow(\App\Services\EntraSignInRequired::class);
    FakeGraph::signIn();
    FakeGraph::$status = 401;
    expect(fn () => $directory->find(SS_UPN))->toThrow(\App\Services\EntraSignInRequired::class)
        ->and(session(\App\Services\EntraDirectory::SESSION_TOKEN))->toBeNull();
});

it('asks for the directory scope at console SSO sign-in, and keeps nothing without it', function () {
    \App\Models\Setting::put('oidc_scopes', 'openid email profile');
    expect(app(\App\Services\OidcService::class)->scopes())->toBe('openid email profile https://graph.microsoft.com/User.Read.All');
    config(['cortendesk.self_service.directory_scope' => '']);
    expect(app(\App\Services\OidcService::class)->scopes())->toBe('openid email profile');

    \App\Services\EntraDirectory::remember(session()->driver(), 'tok', 3600);
    expect(session(\App\Services\EntraDirectory::SESSION_TOKEN))->toBeNull();
});

// --- console --------------------------------------------------------------

/** The owner keys (object IDs) the form holds. */
function ssKeys($component): array
{
    return array_column($component->get('remoteOwners'), 'key');
}

it('adds owners by UPN, mail or a picked match, audited per owner with the object ID', function () {
    $this->device->forceFill(['remote_enabled' => false])->save();
    $someone = FakeGraph::oid('someone@example.org');
    $third = FakeGraph::oid('third@example.org');
    $jane = FakeGraph::oid('jdoe@example.org');

    $form = Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id]);
    expect(ssKeys($form))->toBe([SS_OID]);

    $form->set('remoteNewOwner', ' Someone@Example.org ')
        ->call('addRemoteOwner')
        ->assertHasNoErrors()
        ->assertSet('remoteNewOwner', '');
    // The people picker: three letters list enabled members to pick.
    $form->set('remoteNewOwner', 'jan')
        ->assertSee('Jane Doe')->assertSee('jane.doe@example.org')
        ->call('addRemoteOwner', $jane)
        ->assertSet('remoteMatches', []);
    $form->set('remoteNewOwner', 'third@example.org') // typed, not added: Save adds it
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertHasNoErrors()
        ->assertSet('remoteResult', 'Saved.');

    $rows = $this->device->fresh()->remoteOwners;
    expect($rows->pluck('entra_oid')->sort()->values()->all())->toBe(collect([SS_OID, $someone, $third, $jane])->sort()->values()->all())
        ->and($rows->firstWhere('entra_oid', $jane)->only(['email', 'upn', 'mail', 'display_name']))
        ->toBe(['email' => 'jane.doe@example.org', 'upn' => 'jdoe@example.org', 'mail' => 'jane.doe@example.org', 'display_name' => 'Jane Doe'])
        ->and($this->device->fresh()->remote_enabled)->toBeTrue()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->count())->toBe(3)
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->pluck('summary')->implode("\n"))->toContain('(oid '.$jane.')')
        ->and(ConsoleAudit::where('action', 'device.remote-access')->count())->toBe(1);
});

it('lets an owner added by UPN in the console in with their mail', function () {
    $this->device->remoteOwners()->delete();
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', SS_UPN)
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertHasNoErrors();

    expect($this->device->fresh()->remoteOwners()->sole()->entra_oid)->toBe(SS_OID);
    ssStart(ssJwt(['email' => SS_EMAIL]))->assertOk();
});

it('people picker lists only enabled members, matching name, mail or UPN', function () {
    $form = Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id]);

    $names = fn () => array_column($form->get('remoteMatches'), 'display_name');
    $form->set('remoteNewOwner', 'pe');
    expect($form->get('remoteMatches'))->toBe([]);
    $form->set('remoteNewOwner', 'person');
    // Staff Person is already an owner; Gone is disabled; Guest is a guest.
    expect($names())->toBe(['Other Person']);
    $form->set('remoteNewOwner', 'jdoe@');
    expect($names())->toBe(['Jane Doe']);

    $search = collect(FakeGraph::$requests)->last();
    expect(rawurldecode($search))->toContain('$search="displayName:jdoe@" OR "mail:jdoe@" OR "userPrincipalName:jdoe@"')
        ->toContain('$top=8');
});

it('refuses unknown, disabled and guest people and saves nothing', function (string $typed, string $error) {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', $typed)
        ->call('saveRemoteAccess')
        ->assertHasErrors('remoteNewOwner')
        ->assertSee($error);

    expect(ssKeys(Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])))->toBe([SS_OID])
        ->and(ConsoleAudit::count())->toBe(0);
})->with([
    ['nobody@example.org', 'Nobody in Entra ID is nobody@example.org'],
    ['gone@example.org', 'Gone Person is disabled in Entra ID'],
    ['guest@partner.example', 'Guest Person is a guest'],
    ['not an email', 'Nobody in Entra ID matches not an email'],
    ['a@', 'Enter a valid email address'],
]);

it('refuses a disabled or unknown object ID from the picker', function () {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('addRemoteOwner', FakeGraph::oid('gone@example.org'))->assertHasErrors('remoteNewOwner')
        ->call('addRemoteOwner', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa')->assertHasErrors('remoteNewOwner')
        ->call('addRemoteOwner', '<script>')->assertHasErrors('remoteNewOwner');
});

it('says when Entra cannot be searched and adds nobody', function () {
    FakeGraph::$down = true;
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', 'jane')
        ->assertHasErrors('remoteNewOwner')
        ->assertSee('cannot be searched')
        ->call('addRemoteOwner', FakeGraph::oid('jdoe@example.org'))
        ->assertSee('cannot be reached');
    expect($this->device->fresh()->remoteOwners()->count())->toBe(1);
});

it('asks the admin to sign in again without a delegated token, and adds nobody by hand', function () {
    \App\Services\EntraDirectory::forget();
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', 'jane')
        ->assertSee('sign in again with Microsoft')
        ->set('remoteNewOwner', 'third@example.org')
        ->call('saveRemoteAccess')
        ->assertHasErrors('remoteNewOwner')
        ->assertSee('sign in again with Microsoft');
    expect($this->device->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([SS_OID])
        ->and(FakeGraph::$requests)->toBe([]);
});

it('keeps the owner list out of the browser\'s hands', function () {
    $form = Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id]);
    foreach (['remoteOwners' => [['key' => 'x', 'oid' => 'x']], 'remoteMatches' => [], 'remoteDeviceId' => 999] as $property => $value) {
        try {
            $form->set($property, $value);
            $this->fail($property.' was writable');
        } catch (\Throwable $e) {
            expect(strtolower($e->getMessage()))->toContain('locked');
        }
    }
    expect(ssKeys(Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])))->toBe([SS_OID]);
});

it('needs an owner for access', function () {
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', SS_OID)
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess');

    $device = $this->device->fresh();
    expect($device->remoteOwners()->count())->toBe(0)
        ->and($device->remote_enabled)->toBeFalse()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.remove')->count())->toBe(1);
});

it('ends only the removed owner\'s session', function () {
    ssOwn($this->device, SS_EMAIL, 'second@example.org');
    ssStart()->assertOk();
    $mine = SelfServiceSession::sole();

    // Removing someone else leaves the connected owner alone.
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', FakeGraph::oid('second@example.org'))
        ->call('saveRemoteAccess');
    expect($mine->fresh()->ended_at)->toBeNull();

    $conn = AuditConnection::create(['action' => 'new', 'conn_id' => 7, 'rustdesk_id' => SS_PEER, 'from_peer' => 'web-self-'.$mine->id]);
    Livewire::actingAs($this->admin)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('removeRemoteOwner', SS_OID)
        ->call('addRemoteOwner', FakeGraph::oid('new@example.org'))
        ->call('saveRemoteAccess');

    expect($mine->fresh()->end_reason)->toBe('console_change')
        ->and($conn->fresh()->disconnect_requested_at)->not->toBeNull()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.remove')->pluck('summary')->implode("\n"))
        ->toContain('second@example.org')->toContain(SS_EMAIL)->toContain('(oid '.SS_OID.')');
});

it('needs device write access to change remote access', function () {
    $viewer = User::factory()->create(['role_id' => \App\Models\Role::create([
        'name' => 'Device viewer', 'permissions' => \App\Models\Role::normalizePermissions(['device' => 'r']),
    ])->id]);
    $this->device->forceFill(['user_id' => $viewer->id])->save();

    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->assertSee(SS_EMAIL)
        ->call('removeRemoteOwner', SS_OID)
        ->assertForbidden();
    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->call('saveRemoteAccess')
        ->assertForbidden();
    Livewire::actingAs($viewer)->test(DeviceRemoteAccess::class, ['deviceId' => $this->device->id])
        ->set('remoteNewOwner', 'jane');
    expect($this->device->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([SS_OID])
        ->and(collect(FakeGraph::$requests)->filter(fn ($u) => str_contains($u, 'search'))->count())->toBe(0);

    Livewire::actingAs($viewer)->test(DeviceList::class)
        ->assertDontSee('ri-home-wifi-line', false)
        ->call('openRemoteAccess', $this->device->id)
        ->assertForbidden();
});

it('opens remote access from the Devices row and suggests the Entra user of the Windows user', function () {
    $pc = Device::create(['rustdesk_id' => '555666777', 'uuid' => 'u-2', 'hostname' => 'laptop', 'username' => 'CORP\\JDoe']);
    $jane = FakeGraph::oid('jdoe@example.org');

    $list = Livewire::actingAs($this->admin)->test(DeviceList::class)
        ->assertSee('ri-home-wifi-line', false)
        ->assertSee('Remote access (My PC): on')
        ->assertSee('Remote access (My PC): off')
        ->call('openRemoteAccess', $pc->id)
        ->assertSet('remoteOpen', true)
        ->assertSee('Add Jane Doe (jane.doe@example.org)') // onPremisesSamAccountName jdoe
        ->call('addRemoteOwner', $jane)
        ->assertDontSee('Add Jane Doe')
        ->set('remoteEnabled', true)
        ->call('saveRemoteAccess')
        ->assertSet('remoteOpen', false)
        ->assertSet('bulkResult', 'Remote access for 555666777: saved.');

    expect($pc->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([$jane])
        ->and($pc->fresh()->remoteAccessOn())->toBeTrue()
        ->and(ConsoleAudit::where('action', 'device.remote-owner.add')->where('target_id', '555666777')->count())->toBe(1);

    $list->call('openRemoteAccess', $pc->id)->call('closeRemoteAccess')->assertSet('remoteOpen', false);
});

it('suggests by UPN prefix when the on-premises account name does not match', function () {
    config(['cortendesk.self_service.owner_domain' => 'example.org']);
    $device = new Device(['username' => 'CORP\\other']);
    expect(\App\Services\RemoteOwners::suggestFor($device)['oid'])->toBe(FakeGraph::oid('other@example.org'));

    // Disabled people and people Entra does not know suggest nothing; neither does Graph down.
    expect(\App\Services\RemoteOwners::suggestFor(new Device(['username' => 'gone'])))->toBeNull()
        ->and(\App\Services\RemoteOwners::suggestFor(new Device(['username' => 'nobody'])))->toBeNull();
    FakeGraph::$down = true;
    expect(\App\Services\RemoteOwners::suggestFor(new Device(['username' => 'third'])))->toBeNull();
});

it('turns remote access off from the Devices row and ends the open session', function () {
    ssStart()->assertOk();

    Livewire::actingAs($this->admin)->test(DeviceList::class)
        ->call('openRemoteAccess', $this->device->id)
        ->set('remoteEnabled', false)
        ->call('saveRemoteAccess');

    expect($this->device->fresh()->remote_enabled)->toBeFalse()
        ->and($this->device->fresh()->remoteOwners()->pluck('entra_oid')->all())->toBe([SS_OID])
        ->and(SelfServiceSession::sole()->end_reason)->toBe('console_change')
        ->and(ConsoleAudit::where('action', 'device.remote-access')->value('summary'))->toBe('Remote access for '.SS_PEER.' turned off');
});

it('hides the remote access icon when self-service is off', function () {
    config(['cortendesk.self_service.enabled' => false]);
    Livewire::actingAs($this->admin)->test(DeviceList::class)->assertDontSee('ri-home-wifi-line', false);
});

it('opens remote access only for devices in the actor\'s fleet', function () {
    $owner = User::factory()->create();
    $this->device->forceFill(['user_id' => $this->admin->id])->save();
    $role = \App\Models\Role::create(['name' => 'Device admin', 'permissions' => \App\Models\Role::normalizePermissions(['device' => 'rw'])]);
    $owner->forceFill(['role_id' => $role->id])->save();

    Livewire::actingAs($owner)->test(DeviceList::class)
        ->call('openRemoteAccess', $this->device->id)
        ->assertNotFound();
});

it('reads the Windows user for the suggestion', function (string $username, ?string $expected) {
    expect(\App\Services\RemoteOwners::windowsUser(new Device(['username' => $username])))->toBe($expected);
})->with([
    ['jdoe', 'jdoe'],
    ['CORP\\J.Doe', 'j.doe'],
    ['jdoe@corp.local', 'jdoe'],
    ['Administrator', null],
    ['', null],
    ['two words', null],
]);
