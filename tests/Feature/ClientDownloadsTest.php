<?php

use App\Http\Middleware\NoTimeLimit;
use App\Livewire\ClientDownloadManager;
use App\Models\ClientDownload;
use App\Models\Setting;
use App\Models\User;
use App\Support\ClientPlatform;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Client downloads (issue #43, PR #44). The public routes hand files to
 * anonymous visitors, so what matters most: only published rows exist as far
 * as an outsider can tell, and nothing served can execute in the browser.
 */

function makeDownload(array $overrides = []): ClientDownload
{
    Storage::fake(ClientDownload::DISK);
    $name = $overrides['filename'] ?? 'stored-abc123.exe';
    Storage::disk(ClientDownload::DISK)->put($name, 'binary-bytes');

    return ClientDownload::create(array_merge([
        'label' => 'Support client',
        'platform' => 'windows',
        'arch' => 'x86_64',
        'filename' => $name,
        'original_name' => 'rustdesk-support.exe',
        'size' => 12,
        'is_published' => true,
        'sort_order' => 0,
    ], $overrides));
}

it('serves the public page without auth and lists only published builds', function () {
    makeDownload(['label' => 'Public build']);
    makeDownload(['label' => 'Staged build', 'is_published' => false, 'filename' => 'stored-def456.exe']);

    $this->get('/downloads')
        ->assertOk()
        ->assertSee('Public build')
        ->assertDontSee('Staged build');
});

it('streams a published build as a nosniff attachment', function () {
    $download = makeDownload();

    $response = $this->get('/downloads/'.$download->id)->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('Content-Type', 'application/octet-stream');
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->streamedContent())->toBe('binary-bytes');
    expect($download->fresh()->download_count)->toBe(1);
});

it('hands the file to nginx with X-Accel-Redirect when the image sets it up', function () {
    config(['cortendesk.downloads_accel' => '/_cortendesk_downloads']);
    $download = makeDownload(['original_name' => 'Support – Client.exe']);

    $response = $this->get('/downloads/'.$download->id)->assertOk();

    $response->assertHeader('X-Accel-Redirect', '/_cortendesk_downloads/stored-abc123.exe');
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('Content-Type', 'application/octet-stream');
    expect($response->headers->get('Content-Disposition'))
        ->toContain('attachment')
        ->toContain('filename="Support _ Client.exe"')
        ->toContain("filename*=utf-8''Support%20%E2%80%93%20Client.exe")
        ->and($response->getContent())->toBe('')
        ->and($download->fresh()->download_count)->toBe(1);
});

it('still 404s an unpublished build when nginx sends the files', function () {
    config(['cortendesk.downloads_accel' => '/_cortendesk_downloads']);
    $download = makeDownload(['is_published' => false]);

    $this->get('/downloads/'.$download->id)
        ->assertNotFound()
        ->assertHeaderMissing('X-Accel-Redirect');
});

it('404s an unpublished build so outsiders learn nothing about staging', function () {
    $download = makeDownload(['is_published' => false]);

    $this->get('/downloads/'.$download->id)->assertNotFound();
});

it('gates the manager like the settings area', function () {
    $this->actingAs(User::factory()->admin()->create())->get('/client-downloads')->assertOk();
    $this->actingAs(User::factory()->create())->get('/client-downloads')->assertRedirect('/');
});

it('uploads a build, stores it under a random name, and records a hash', function () {
    Storage::fake(ClientDownload::DISK);
    $admin = User::factory()->admin()->create();

    Livewire::actingAs($admin)
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->set('file', UploadedFile::fake()->create('rustdesk-1.4.0-aarch64.apk', 512))
        ->call('save')
        ->assertHasNoErrors();

    $row = ClientDownload::sole();
    expect($row->platform)->toBe('android')
        ->and($row->original_name)->toBe('rustdesk-1.4.0-aarch64.apk')
        // Never stored under the client-chosen name.
        ->and($row->filename)->not->toBe('rustdesk-1.4.0-aarch64.apk')
        ->and($row->sha256)->not->toBeEmpty()
        ->and(Storage::disk(ClientDownload::DISK)->exists($row->filename))->toBeTrue();
});

it('refuses an extension outside the allowlist', function () {
    Storage::fake(ClientDownload::DISK);
    expect(ClientPlatform::extensionAllowed('evil.php'))->toBeFalse();

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->set('file', UploadedFile::fake()->create('evil.php', 10))
        ->call('save')
        ->assertHasErrors('file');

    expect(ClientDownload::count())->toBe(0);
});

it('deletes the bytes with the row', function () {
    $download = makeDownload();
    $file = $download->filename;

    $download->delete();

    expect(Storage::disk(ClientDownload::DISK)->exists($file))->toBeFalse();
});

it('links from the sign-in page only when enabled and something is published', function () {
    // Nothing published: no link, whatever the setting says.
    Setting::put('downloads_on_login', '1');
    $this->get('/login')->assertDontSee('Download the client');

    makeDownload();
    $this->get('/login')->assertSee('Download the client');

    Setting::put('downloads_on_login', '0');
    $this->get('/login')->assertDontSee('Download the client');
});

it('accepts a 90 MB AppImage under the default 512 MB limit (#84)', function () {
    Storage::fake(ClientDownload::DISK);

    expect(ClientDownloadManager::maxKilobytes())->toBe(512 * 1024)
        // Livewire's temp-upload rule stays 1 MB looser than the app's limit.
        ->and(config('livewire.temporary_file_upload.rules'))->toContain('max:'.(513 * 1024));

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->assertSee('Up to 512 MB')
        ->set('file', UploadedFile::fake()->create('rustdesk-1.4.2-x86_64.AppImage', 90000))
        ->call('save')
        ->assertHasNoErrors();

    $row = ClientDownload::sole();
    expect($row->platform)->toBe('linux')
        ->and($row->size)->toBe(90000 * 1024);
});

it('names the configured limit when a build is too large (#84)', function () {
    Storage::fake(ClientDownload::DISK);
    config(['cortendesk.downloads_max_kb' => 2048]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->assertSee('Up to 2 MB')
        ->set('file', UploadedFile::fake()->create('rustdesk.exe', 2500))
        ->call('save')
        ->assertHasErrors(['file' => 'max'])
        ->assertSee('larger than the 2 MB upload limit');

    expect(ClientDownload::count())->toBe(0);
});

it('hands the browser what it needs to refuse a file before uploading it (#192)', function () {
    config(['cortendesk.downloads_max_kb' => 2048]);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->assertSeeHtml('data-max-bytes="'.(2048 * 1024).'"')
        ->assertSeeHtml('data-extensions="'.implode(',', ClientPlatform::allowedExtensions()).'"')
        ->assertSee('That file type is not an installer')
        ->assertSee('larger than the 2 MB upload limit');
});

it('still refuses a wrong file type on the server (#192)', function () {
    Storage::fake(ClientDownload::DISK);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->set('file', UploadedFile::fake()->create('debian.iso', 100))
        ->set('label', 'Debian')
        ->call('save')
        ->assertHasErrors('file');

    expect(ClientDownload::count())->toBe(0);
});

it('keeps the upload URL valid for longer as the limit grows (#192)', function () {
    $minutes = function (array $env): int {
        foreach ($env as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            return (require config_path('livewire.php'))['temporary_file_upload']['max_upload_time'];
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    };

    expect(config('livewire.temporary_file_upload.max_upload_time'))->toBe(60)
        ->and($minutes(['CORTENDESK_DOWNLOADS_MAX_MB' => '100']))->toBe(60)
        ->and($minutes(['CORTENDESK_DOWNLOADS_MAX_MB' => '10240']))->toBe(1200)
        ->and($minutes(['CORTENDESK_DOWNLOADS_MAX_MB' => '102400']))->toBe(1440);
});

it('moves the upload into place and leaves no temporary copy behind (#192)', function () {
    Storage::fake(ClientDownload::DISK);
    $tmp = Storage::fake('tmp-for-tests');

    Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->set('file', UploadedFile::fake()->createWithContent('rustdesk-1.4.0-x86_64.exe', 'installer-bytes'))
        ->call('save')
        ->assertHasNoErrors();

    $row = ClientDownload::sole();
    $stored = Storage::disk(ClientDownload::DISK)->path($row->filename);

    expect(file_get_contents($stored))->toBe('installer-bytes')
        ->and($row->sha256)->toBe(hash('sha256', 'installer-bytes'))
        // nginx serves the file as its own user, so it must be world-readable.
        ->and(fileperms($stored) & 0777)->toBe(0644)
        ->and($tmp->allFiles())->toBe([]);
});

it('says so when the build cannot be stored, and keeps no row (#192)', function () {
    Storage::fake('tmp-for-tests');
    // A downloads folder that cannot exist: its parent is a regular file.
    $blocker = tempnam(sys_get_temp_dir(), 'cd');
    config(['filesystems.disks.'.ClientDownload::DISK.'.root' => $blocker.'/downloads']);
    Storage::forgetDisk(ClientDownload::DISK);

    try {
        Livewire::actingAs(User::factory()->admin()->create())
            ->test(ClientDownloadManager::class)
            ->call('create')
            ->set('file', UploadedFile::fake()->createWithContent('rustdesk-1.4.0-x86_64.exe', 'installer-bytes'))
            ->call('save')
            ->assertHasErrors('file')
            ->assertSee(__('messages.build_not_stored'));
    } finally {
        unlink($blocker);
        Storage::forgetDisk(ClientDownload::DISK);
    }

    expect(ClientDownload::count())->toBe(0);
});

it('gives the upload endpoint no time limit and keeps the throttle (#192)', function () {
    expect(config('livewire.temporary_file_upload.middleware'))
        ->toBe(['throttle:60,1', NoTimeLimit::class]);

    $route = collect(app('router')->getRoutes())->first(fn ($r) => str_ends_with($r->uri(), '/upload-file'));

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('throttle:60,1', NoTimeLimit::class);
});

it('stages uploads on a disk of their own that an install can move (#192)', function () {
    $root = function (array $env): string {
        foreach ($env as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            return (require config_path('filesystems.php'))['disks']['incoming']['root'];
        } finally {
            foreach (array_keys($env) as $key) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    };

    expect(config('livewire.temporary_file_upload.disk'))->toBe('incoming')
        ->and($root([]))->toBe(storage_path('app/private'))
        ->and($root(['CORTENDESK_UPLOAD_TMP' => '/data/downloads/.incoming']))->toBe('/data/downloads/.incoming');
});

it('drops a staged upload when the dialog is closed without saving (#192)', function () {
    Storage::fake(ClientDownload::DISK);
    $tmp = Storage::fake('tmp-for-tests');

    $page = Livewire::actingAs(User::factory()->admin()->create())
        ->test(ClientDownloadManager::class)
        ->call('create')
        ->set('file', UploadedFile::fake()->createWithContent('rustdesk-1.4.0-x86_64.exe', 'installer-bytes'));

    expect($tmp->allFiles())->not->toBe([]);

    $page->call('closeModal');

    expect($tmp->allFiles())->toBe([])
        ->and(ClientDownload::count())->toBe(0);
});
