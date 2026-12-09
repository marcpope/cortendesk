<?php

namespace App\Livewire\Concerns;

use App\Models\Device;
use App\Models\SelfServiceSession;
use App\Services\EntraDirectory;
use App\Services\EntraSignInRequired;
use App\Services\EntraUnavailable;
use App\Services\RemoteOwners;
use App\Services\SelfService;
use App\Services\WebClientAddressBookPassword;
use Livewire\Attributes\Locked;

/**
 * The remote access form (self-service, /my): the on/off switch and the
 * device's owners, edited locally and written by Save through
 * RemoteOwners::save, which audits and ends the sessions that lost access.
 * Shared by the device page card and the Devices list dialog; the host uses
 * AuthorizesConsole.
 *
 * Owners are Entra users (matched on /my by object ID). The box takes a
 * name, UPN or mail: three characters or more list matching people from
 * Microsoft Graph, read with the admin's own delegated token from their SSO
 * sign-in (EntraDirectory), to pick from; Add (or Enter) takes the one person a UPN or
 * mail names. The owner list and the matches are server state (#[Locked]):
 * the browser can only add what Graph returned.
 */
trait EditsRemoteAccess
{
    /** Most owners one device may have. */
    public const REMOTE_MAX_OWNERS = 50;

    public const SIGN_IN_AGAIN = 'Sign out and sign in again with Microsoft to look people up in Entra ID.';

    /** The people picker starts at this many characters. */
    public const REMOTE_SEARCH_MIN = 3;

    #[Locked]
    public int $remoteDeviceId = 0;

    /** @var list<array<string, mixed>> RemoteOwners form owners */
    #[Locked]
    public array $remoteOwners = [];

    /** @var list<array<string, mixed>> people picker matches (RemoteOwners form owners) */
    #[Locked]
    public array $remoteMatches = [];

    public bool $remoteEnabled = false;

    public string $remoteNewOwner = '';

    public string $remoteResult = '';

    protected function loadRemoteAccess(int $id): void
    {
        $device = $this->remoteDevice($id);
        $this->remoteDeviceId = $device->id;
        $this->remoteOwners = RemoteOwners::ownersOf($device);
        $this->remoteEnabled = (bool) $device->remote_enabled;
        $this->remoteNewOwner = '';
        $this->remoteMatches = [];
        $this->resetValidation('remoteNewOwner');
    }

    private function remoteDevice(int $id): Device
    {
        return Device::query()->visibleTo(auth()->user())->with('remoteOwners')->findOrFail($id);
    }

    private function remoteDirectory(): EntraDirectory
    {
        return app(EntraDirectory::class);
    }

    /** People picker: list Entra users matching what is typed. */
    public function updatedRemoteNewOwner(): void
    {
        $this->remoteMatches = [];
        $this->resetValidation('remoteNewOwner');
        $term = trim($this->remoteNewOwner);
        if (mb_strlen($term) < self::REMOTE_SEARCH_MIN || ! $this->consoleAllows('device', 'rw')) {
            return;
        }
        try {
            $have = array_column($this->remoteOwners, 'key');
            $this->remoteMatches = array_values(array_filter(
                array_map(RemoteOwners::fromUser(...), $this->remoteDirectory()->search($term)),
                fn ($o) => ! in_array($o['key'], $have, true),
            ));
        } catch (EntraSignInRequired) {
            $this->addError('remoteNewOwner', self::SIGN_IN_AGAIN);
        } catch (EntraUnavailable) {
            $this->addError('remoteNewOwner', 'Entra ID cannot be searched right now. Try again shortly.');
        }
    }

    /**
     * Add a person to the list (saved by Save): a picker match or the
     * suggestion chip by object ID, else the one Entra user the typed UPN,
     * mail or name stands for.
     */
    public function addRemoteOwner(?string $oid = null): bool
    {
        $this->authorizeConsole('device', 'rw');
        $this->remoteResult = '';
        $this->resetValidation('remoteNewOwner');

        try {
            $user = $oid !== null ? $this->pickedUser($oid) : $this->typedUser(trim($this->remoteNewOwner));
        } catch (EntraSignInRequired) {
            $this->addError('remoteNewOwner', self::SIGN_IN_AGAIN);

            return false;
        } catch (EntraUnavailable) {
            $this->addError('remoteNewOwner', 'Entra ID cannot be reached right now. Try again shortly.');

            return false;
        }
        if (is_string($user)) {
            $this->addError('remoteNewOwner', $user);

            return false;
        }

        $owner = RemoteOwners::fromUser($user);
        if (! in_array($owner['key'], array_column($this->remoteOwners, 'key'), true)) {
            if (count($this->remoteOwners) >= self::REMOTE_MAX_OWNERS) {
                $this->addError('remoteNewOwner', 'At most '.self::REMOTE_MAX_OWNERS.' owners.');

                return false;
            }
            $this->remoteOwners[] = $owner;
            usort($this->remoteOwners, fn ($a, $b) => strcmp((string) $a['email'], (string) $b['email']));
        }
        $this->remoteNewOwner = '';
        $this->remoteMatches = [];
        $this->resetValidation('remoteNewOwner');

        return true;
    }

    /** @return array<string, mixed>|string the user, or why not */
    private function pickedUser(string $oid): array|string
    {
        $oid = strtolower(trim($oid));
        if (! EntraDirectory::isOid($oid)) {
            return 'Pick a person from the list.';
        }
        $user = $this->remoteDirectory()->user($oid);

        return $this->usable($user, $oid);
    }

    /** @return array<string, mixed>|string the user, or why not */
    private function typedUser(string $typed): array|string
    {
        if ($typed === '') {
            return 'Type a name, UPN or email.';
        }
        if (str_contains($typed, '@')) {
            $email = RemoteOwners::normalize($typed);
            if ($email === null) {
                return 'Enter a valid email address.';
            }

            return $this->usable($this->remoteDirectory()->find($email), $email);
        }
        if (mb_strlen($typed) < self::REMOTE_SEARCH_MIN) {
            return 'Type at least '.self::REMOTE_SEARCH_MIN.' characters.';
        }
        $matches = $this->remoteDirectory()->search($typed, 2);

        return count($matches) === 1 ? $matches[0] : ($matches === [] ? 'Nobody in Entra ID matches '.$typed.'.' : 'Several people match: pick one from the list.');
    }

    /** @return array<string, mixed>|string */
    private function usable(?array $user, string $asked): array|string
    {
        return match (true) {
            $user === null => 'Nobody in Entra ID is '.$asked.'.',
            ! $user['enabled'] => ($user['display_name'] ?: $asked).' is disabled in Entra ID.',
            ! $user['member'] => ($user['display_name'] ?: $asked).' is a guest, not a member.',
            default => $user,
        };
    }

    public function removeRemoteOwner(string $key): void
    {
        $this->authorizeConsole('device', 'rw');
        $this->remoteResult = '';
        $this->remoteOwners = array_values(array_filter($this->remoteOwners, fn ($o) => $o['key'] !== $key));
    }

    /**
     * Write the form. Text still in the box is added first, so typing a UPN
     * and pressing Save does what it looks like. Null when the form has an
     * error, else whether anything changed.
     */
    protected function persistRemoteAccess(): ?bool
    {
        $this->authorizeConsole('device', 'rw');
        if (trim($this->remoteNewOwner) !== '' && ! $this->addRemoteOwner()) {
            return null;
        }
        $owners = array_slice($this->remoteOwners, 0, self::REMOTE_MAX_OWNERS);

        $changed = RemoteOwners::save($this->remoteDevice($this->remoteDeviceId), $owners, $this->remoteEnabled);
        $this->loadRemoteAccess($this->remoteDeviceId);
        $this->remoteResult = $changed ? 'Saved.' : 'No change.';

        return $changed;
    }

    /** What the form partial (livewire.partials.remote-access-form) needs. */
    protected function remoteAccessViewData(): array
    {
        $device = $this->remoteDevice($this->remoteDeviceId);
        $canEdit = $this->consoleAllows('device', 'rw');
        $suggestion = $canEdit ? RemoteOwners::suggestFor($device) : null;
        $suggestion = $suggestion !== null ? RemoteOwners::fromUser($suggestion) : null;

        return [
            'raDevice' => $device,
            'raCanEdit' => $canEdit,
            'raFeatureOn' => SelfService::enabled(),
            'raHasPassword' => WebClientAddressBookPassword::escrowedEntryFor($device->rustdesk_id) !== null,
            'raSuggestion' => $suggestion !== null && ! in_array($suggestion['key'], array_column($this->remoteOwners, 'key'), true) ? $suggestion : null,
            'raLive' => SelfServiceSession::query()->live()->where('device_id', $device->id)->get(),
        ];
    }
}
