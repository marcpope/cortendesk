<?php

namespace App\Http\Controllers\AdminApi;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use App\Services\DeviceAddressBooks;
use App\Services\DuplicateDevices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DevicesController extends AdminApiController
{
    /**
     * GET /api/v1/devices — filters: id, name, user, group (owner's user
     * group), device_group, offline_days.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $devices = Device::query()
            ->ownershipVisibleTo($actor)
            ->with(['user', 'group'])
            ->when($request->filled('id'), fn ($q) => $q
                ->where('rustdesk_id', 'like', '%'.$request->query('id').'%'))
            ->when($request->filled('name'), function ($q) use ($request) {
                $s = '%'.$request->query('name').'%';
                $q->where(fn ($q) => $q->where('alias', 'like', $s)
                    ->orWhere('hostname', 'like', $s));
            })
            ->when($request->filled('user'), function ($q) use ($request) {
                $s = '%'.$request->query('user').'%';
                $q->whereHas('user', fn ($u) => $u->where('username', 'like', $s)
                    ->orWhere('name', 'like', $s));
            })
            ->when($request->filled('group'), function ($q) use ($request) {
                $group = $request->query('group');
                $q->whereHas('user.groups', fn ($g) => is_numeric($group)
                    ? $g->where('user_groups.id', (int) $group)
                    : $g->where('user_groups.name', $group));
            })
            ->when($request->filled('device_group'), function ($q) use ($request) {
                $dg = $request->query('device_group');
                is_numeric($dg)
                    ? $q->where('device_group_id', (int) $dg)
                    : $q->whereHas('group', fn ($g) => $g->where('name', $dg));
            })
            ->when($request->filled('offline_days'), function ($q) use ($request) {
                $cutoff = now()->subDays((int) $request->query('offline_days'));
                $q->where(fn ($q) => $q->whereNull('last_online_at')
                    ->orWhere('last_online_at', '<', $cutoff));
            })
            ->orderBy('rustdesk_id')
            ->paginate($this->perPage($request));

        // One pass for the page, not one per device.
        $duplicates = DuplicateDevices::in(Device::query()->visibleTo($actor));

        return $this->paginated($devices, fn (Device $d) => $this->serialize($d, $actor, $duplicates));
    }

    /** GET /api/v1/devices/{device}. */
    public function show(Request $request, Device $device): JsonResponse
    {
        $this->authorizeDevice($request, $device);

        return $this->ok($this->serialize($device->load(['user', 'group']), $this->actor($request)));
    }

    /** POST /api/v1/devices/{device}/enable — clear disabled flag (soft-restore). */
    public function enable(Request $request, Device $device): JsonResponse
    {
        $this->authorizeDevice($request, $device);

        if ($device->trashed()) {
            $device->restore();
        }

        ConsoleAudit::record('device.enable', 'Enabled device '.$device->rustdesk_id.' (API)', 'device', $device->rustdesk_id);

        return $this->ok($this->serialize($device, $this->actor($request)), 'Device enabled.');
    }

    /** POST /api/v1/devices/{device}/disable — soft-delete (revocable). */
    public function disable(Request $request, Device $device): JsonResponse
    {
        $this->authorizeDevice($request, $device);

        $device->delete();

        ConsoleAudit::record('device.disable', 'Disabled device '.$device->rustdesk_id.' (API)', 'device', $device->rustdesk_id);

        return $this->ok(null, 'Device disabled.');
    }

    /**
     * DELETE /api/v1/devices/{device}. Permanent. With
     * remove_from_address_books=true (needs address_book:rw on the token too)
     * the device's entries leave every address book the token's owner may edit
     * as well (issue #85); for an administrator's token that is every book.
     * Off by default so existing callers see no change.
     */
    public function destroy(Request $request, Device $device): JsonResponse
    {
        $this->authorizeDevice($request, $device);

        $fromBooks = $request->boolean('remove_from_address_books');
        if ($fromBooks && ! $this->token($request)->grants('address_book', 'rw')) {
            return $this->fail("Token lacks 'rw' permission on 'address_book'.", 403, 403);
        }

        $actor = $this->actor($request);
        $id = $device->rustdesk_id;
        $device->forceDelete();

        ConsoleAudit::record('device.destroy', 'Destroyed device '.$id.' (API)', 'device', $id);

        if (! $fromBooks) {
            return $this->ok(null, 'Device deleted.');
        }

        $result = DeviceAddressBooks::remove([$id], $actor->is_admin ? null : $actor, ' (API)');

        return $this->ok(['address_book_entries_removed' => $result['removed']], 'Device deleted.');
    }

    /**
     * POST /api/v1/devices/{device}/assign — set owner and/or device group.
     * Accepts user_id|user_name and device_group_id|device_group_name.
     */
    public function assign(Request $request, Device $device): JsonResponse
    {
        $this->authorizeDevice($request, $device);
        $actor = $this->actor($request);
        $changes = [];

        if ($request->has('user_id') || $request->has('user_name')) {
            if ($request->filled('user_id')) {
                $user = User::find($request->input('user_id'));
            } elseif ($request->filled('user_name')) {
                $user = User::where('username', $request->input('user_name'))->first();
            } else {
                $user = null; // explicit unassign
            }

            if (($request->filled('user_id') || $request->filled('user_name')) && ! $user) {
                return $this->fail('User not found.', 404);
            }

            $changes['user_id'] = $user?->id;
        }

        if ($request->has('device_group_id') || $request->has('device_group_name')) {
            if ($request->filled('device_group_id')) {
                $group = DeviceGroup::find($request->input('device_group_id'));
            } elseif ($request->filled('device_group_name')) {
                $group = DeviceGroup::where('name', $request->input('device_group_name'))->first();
            } else {
                $group = null; // explicit unassign
            }

            if (($request->filled('device_group_id') || $request->filled('device_group_name')) && ! $group) {
                return $this->fail('Device group not found.', 404);
            }

            // A folder shares the device with everyone who sees the folder, so
            // it has to be one of the owner's, or the one it is in already.
            if ($group && ! $actor->is_admin && $group->id !== $device->device_group_id
                && ! in_array((int) $group->id, $actor->accessibleDeviceGroupIds(), true)) {
                return $this->fail('Device group not found.', 404);
            }

            $changes['device_group_id'] = $group?->id;
        }

        if ($changes === []) {
            return $this->fail('Nothing to assign; provide user_(id|name) or device_group_(id|name).', 422);
        }

        $device->update($changes);

        ConsoleAudit::record('device.assign', 'Reassigned device '.$device->rustdesk_id.' (API)', 'device', $device->rustdesk_id);

        return $this->ok($this->serialize($device->fresh()->load(['user', 'group']), $actor), 'Device assigned.');
    }

    /** A device outside the owner's scope does not exist as far as the token goes. */
    private function authorizeDevice(Request $request, Device $device): void
    {
        $actor = $this->actor($request);

        if (! $actor->is_admin
            && ! Device::withTrashed()->ownershipVisibleTo($actor)->whereKey($device->getKey())->exists()) {
            $this->deny('Device not found.', 404);
        }
    }

    /**
     * possible_duplicates (issue #91) lists the RustDesk IDs this device looks
     * like among the approved devices the token's owner can see.
     */
    private function serialize(Device $device, User $actor, ?DuplicateDevices $duplicates = null): array
    {
        $duplicates ??= DuplicateDevices::of($device, Device::query()->visibleTo($actor));

        return [
            'id' => $device->id,
            'rustdesk_id' => $device->rustdesk_id,
            'uuid' => $device->uuid,
            'alias' => $device->alias,
            'hostname' => $device->hostname,
            'os' => $device->os,
            'platform' => $device->platform(),
            'cpu' => $device->cpu,
            'memory' => $device->memory,
            'version' => $device->version,
            'username' => $device->username,
            'note' => $device->note,
            'status' => $device->trashed() ? 'disabled' : ($device->isPending() ? 'pending' : 'active'),
            'online' => $device->isOnline(),
            'last_online_at' => $device->last_online_at?->toIso8601String(),
            'last_online_ip' => $device->last_online_ip,
            'registered_ip' => $device->registered_ip,
            'created_at' => $device->created_at?->toIso8601String(),
            'updated_at' => $device->updated_at?->toIso8601String(),
            'user' => $device->user ? ['id' => $device->user->id, 'username' => $device->user->username] : null,
            'device_group' => $device->group ? ['id' => $device->group->id, 'name' => $device->group->name] : null,
            'disabled' => $device->trashed(),
            'possible_duplicates' => $device->trashed() ? [] : $duplicates->rustdeskIdsOf($device->id),
        ];
    }
}
