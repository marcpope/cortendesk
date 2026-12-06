<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\ClientDownload;
use App\Models\ConsoleAudit;
use App\Support\ClientPlatform;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Client Downloads — upload the installers rdgen built and publish them on the
 * sign-in page.
 *
 * Permissions: this screen is part of the `setting` area rather than an area of
 * its own. Areas are a fixed matrix (App\Support\Permissions::CONSOLE_RESOURCES,
 * mirrored by Role and the API-token grid), and "who may publish a download the
 * whole internet can fetch" is the same trust level as "who may edit server
 * settings" — so it reuses `setting` instead of widening that matrix.
 *
 * mount() checks View; every mutator re-checks Manage, because /livewire/update
 * is directly reachable (see the AuthorizesConsole docblock).
 */
class ClientDownloadManager extends Component
{
    use AuthorizesConsole;
    use WithFileUploads;

    public bool $showModal = false;

    /** null = uploading a new build, otherwise the row being edited. */
    public ?int $editing = null;

    /**
     * The pending upload. Deliberately untyped: Livewire hydrates it as a
     * TemporaryUploadedFile only while one is staged, and null the rest of the
     * time.
     */
    public $file = null;

    public string $label = '';

    public string $platform = 'unknown';

    public string $arch = '';

    public string $version = '';

    public string $notes = '';

    public bool $isPublished = true;

    /**
     * Set once the operator edits the label or platform by hand, so a later
     * file pick (a "replace file" on an existing row) cannot silently
     * overwrite what they typed.
     */
    public bool $touchedLabel = false;

    public bool $touchedPlatform = false;

    public function mount(): void
    {
        $this->authorizeConsole('setting', 'r');
    }

    public function create(): void
    {
        $this->authorizeConsole('setting', 'rw');

        $this->resetForm();
        $this->showModal = true;
    }

    public function edit(int $id): void
    {
        $this->authorizeConsole('setting', 'rw');

        $this->resetForm();

        $download = ClientDownload::findOrFail($id);
        $this->editing = $download->id;
        $this->label = $download->label;
        $this->platform = $download->platform;
        $this->arch = $download->arch ?? '';
        $this->version = $download->version ?? '';
        $this->notes = $download->notes ?? '';
        $this->isPublished = $download->is_published;
        // An existing row already has its bytes; the file input is a replace.
        $this->touchedLabel = true;
        $this->touchedPlatform = true;

        $this->showModal = true;
    }

    /**
     * Auto-detect from the filename the moment a file is picked. This is the
     * "detect the platform icon from the file name" half of the feature; the
     * dropdown in the modal is the override, and anything the operator has
     * already typed is left alone.
     */
    public function updatedFile(): void
    {
        $this->authorizeConsole('setting', 'rw');

        if (! $this->file) {
            return;
        }

        $name = $this->file->getClientOriginalName();

        if (! $this->touchedPlatform) {
            $this->platform = ClientPlatform::fromFilename($name);
        }

        if (! $this->touchedLabel) {
            $this->label = ClientPlatform::labelFromFilename($name);
        }

        if ($this->arch === '') {
            $this->arch = ClientPlatform::archFromFilename($name) ?? '';
        }
    }

    public function updatedLabel(): void
    {
        $this->touchedLabel = true;
    }

    public function updatedPlatform(): void
    {
        $this->touchedPlatform = true;
    }

    public function save(): void
    {
        $this->authorizeConsole('setting', 'rw');

        $maxKb = self::maxKilobytes();

        $this->validate([
            // Required only for a new row: editing without picking a file keeps
            // the bytes that are already there.
            'file' => [$this->editing ? 'nullable' : 'required', 'file', 'max:'.$maxKb, function ($attribute, $value, $fail) {
                if ($value && ! ClientPlatform::extensionAllowed($value->getClientOriginalName())) {
                    $fail(__('messages.file_type_not_allowed', ['allowed' => implode(', ', ClientPlatform::allowedExtensions())]));
                }
            }],
            'label' => ['required', 'string', 'max:120'],
            'platform' => ['required', 'in:'.implode(',', ClientPlatform::PLATFORMS)],
            'arch' => ['nullable', 'string', 'max:32'],
            'version' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'file.max' => __('messages.build_too_large', ['mb' => round($maxKb / 1024)]),
        ]);

        $download = $this->editing ? ClientDownload::findOrFail($this->editing) : new ClientDownload;

        // Replacing a file: drop the old bytes only once the new ones are
        // safely written, and never before (a failed store would otherwise
        // leave the row pointing at nothing).
        $previous = $download->filename;

        if ($this->file) {
            $original = $this->file->getClientOriginalName();
            $stored = $this->storedName($original);
            $size = $this->file->getSize();

            // Moving and hashing a multi-gigabyte installer can outlast PHP's
            // execution time limit on a slow disk or CPU (issue #192).
            set_time_limit(0);

            if (! $this->storeUpload($stored)) {
                // The temporary copy is gone either way; the file has to be
                // picked again once there is room for it.
                $this->file = null;
                $this->addError('file', __('messages.build_not_stored'));

                return;
            }

            // Hashed from the STORED bytes, not the temporary upload: it is the
            // stored copy an operator will compare against what rdgen built.
            $disk = Storage::disk(ClientDownload::DISK);
            $sha256 = hash_file('sha256', $disk->path($stored)) ?: null;

            $download->fill([
                'filename' => $stored,
                'original_name' => $original,
                'size' => $size,
                'sha256' => $sha256,
            ]);
        }

        $download->fill([
            'label' => trim($this->label),
            'platform' => $this->platform,
            'arch' => trim($this->arch) !== '' ? trim($this->arch) : null,
            'version' => trim($this->version) !== '' ? trim($this->version) : null,
            'notes' => trim($this->notes) !== '' ? trim($this->notes) : null,
            'is_published' => $this->isPublished,
        ]);

        if (! $this->editing) {
            $download->uploaded_by = auth()->id();
            $download->sort_order = (int) ClientDownload::max('sort_order') + 1;
        }

        $download->save();

        if ($previous && $previous !== $download->filename) {
            Storage::disk(ClientDownload::DISK)->delete($previous);
        }

        ConsoleAudit::record(
            $this->editing ? 'client_download.update' : 'client_download.create',
            ($this->editing ? 'Updated' : 'Uploaded').' client download '.$download->label
                .' ('.$download->original_name.')',
            'client_download',
            (string) $download->id,
        );

        $this->closeModal();
    }

    public function togglePublished(int $id): void
    {
        $this->authorizeConsole('setting', 'rw');

        $download = ClientDownload::findOrFail($id);
        $download->is_published = ! $download->is_published;
        $download->save();

        ConsoleAudit::record(
            'client_download.'.($download->is_published ? 'publish' : 'unpublish'),
            ($download->is_published ? 'Published' : 'Unpublished').' client download '.$download->label,
            'client_download',
            (string) $download->id,
        );
    }

    public function move(int $id, string $direction): void
    {
        $this->authorizeConsole('setting', 'rw');

        $ordered = ClientDownload::ordered()->get()->values();
        $index = $ordered->search(fn (ClientDownload $d) => $d->id === $id);

        if ($index === false) {
            return;
        }

        $target = $direction === 'up' ? $index - 1 : $index + 1;

        if ($target < 0 || $target >= $ordered->count()) {
            return;
        }

        // Rewrite the whole column: sort_order starts life as an append
        // counter, so neighbouring rows can share a value and a bare swap
        // would be a no-op.
        $reordered = $ordered->all();
        [$reordered[$index], $reordered[$target]] = [$reordered[$target], $reordered[$index]];

        foreach ($reordered as $position => $download) {
            $download->update(['sort_order' => $position + 1]);
        }
    }

    public function deleteDownload(int $id): void
    {
        $this->authorizeConsole('setting', 'rw');

        $download = ClientDownload::findOrFail($id);
        $label = $download->label;
        $download->delete(); // the model's deleting hook removes the file

        ConsoleAudit::record(
            'client_download.delete',
            'Deleted client download '.$label,
            'client_download',
            (string) $id,
        );
    }

    public function closeModal(): void
    {
        $this->showModal = false;
        $this->resetForm();
    }

    private function resetForm(): void
    {
        // An upload nobody saved would otherwise sit in the scratch folder
        // until Livewire's own clean-up, a day later at the earliest.
        if ($this->file instanceof TemporaryUploadedFile) {
            @unlink($this->file->getRealPath().'.json');
            $this->file->delete();
        }

        $this->reset('editing', 'file', 'label', 'arch', 'version', 'notes',
            'touchedLabel', 'touchedPlatform');
        $this->platform = 'unknown';
        $this->isPublished = true;
        $this->resetValidation();
    }

    /**
     * Put the staged upload on the downloads disk and drop the temporary copy.
     *
     * A rename when both sit on one filesystem, as in the Docker image: instant,
     * and no second copy of a multi-gigabyte installer. A copy otherwise. The
     * downloads disk does not throw, so a full disk shows up as a short or
     * missing file; false then, with nothing left behind.
     */
    private function storeUpload(string $stored): bool
    {
        $source = $this->file->getRealPath();
        $bytes = is_file($source) ? filesize($source) : false;

        try {
            // Throws when the downloads folder cannot be created at all.
            $disk = Storage::disk(ClientDownload::DISK);
            $target = $disk->path($stored);

            if ($bytes !== false && @rename($source, $target)) {
                // The temporary file was private to PHP; nginx sends the stored one.
                @chmod($target, 0644);
            } elseif ($bytes !== false) {
                $this->file->storeAs('', $stored, ['disk' => ClientDownload::DISK]);
            }

            clearstatcache(true, $target);
            $ok = $bytes !== false && is_file($target) && filesize($target) === $bytes;

            if (! $ok) {
                $disk->delete($stored);
            }
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }

        // Whatever is left of the temporary copy, and Livewire's note of the
        // original name and type beside it.
        @unlink($source);
        @unlink($source.'.json');

        return $ok;
    }

    /**
     * Basename to store the bytes under. Never the uploaded name: it decides a
     * path on disk, and the original is kept in its own column for the
     * Content-Disposition filename.
     */
    private function storedName(string $original): string
    {
        $extension = ClientPlatform::extension($original);
        $base = Str::slug(pathinfo($original, PATHINFO_FILENAME)) ?: 'client';

        return Str::limit($base, 80, '').'-'.Str::random(8).($extension ? '.'.$extension : '');
    }

    /**
     * Upload ceiling in KB. The Docker image sizes nginx and PHP above it from
     * the same variable; past those the request is dropped before Laravel sees
     * it, and the operator gets an empty page instead of a validation message.
     */
    public static function maxKilobytes(): int
    {
        return max(1024, (int) config('cortendesk.downloads_max_kb', 512 * 1024));
    }

    public function render()
    {
        return view('livewire.client-download-manager', [
            'downloads' => ClientDownload::ordered()->with('uploader')->get(),
            'platformOptions' => ClientPlatform::options(),
            'maxKb' => self::maxKilobytes(),
            'canManage' => $this->consoleAllows('setting', 'rw'),
        ]);
    }
}
