<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Livewire\Concerns\EditsRemoteAccess;
use Livewire\Component;

/**
 * "Remote access" on the device page: who may reach this device from the
 * self-service page (/my), and whether they may now. Seeing it needs device
 * read access; changing it needs write access. The same form opens from the
 * Devices list (DeviceList, remote access icon).
 */
class DeviceRemoteAccess extends Component
{
    use AuthorizesConsole, EditsRemoteAccess;

    public function mount(int $deviceId): void
    {
        $this->authorizeConsole('device', 'r');
        $this->loadRemoteAccess($deviceId);
    }

    public function saveRemoteAccess(): void
    {
        $this->persistRemoteAccess();
    }

    public function render()
    {
        return view('livewire.device-remote-access', $this->remoteAccessViewData());
    }
}
