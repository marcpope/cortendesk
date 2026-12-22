<?php

namespace App\Http\Controllers\AdminApi;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceShare;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Share links through the admin API: the same links as the device page's
 * "Share screen" card (App\Livewire\DeviceShares), for automation such as a
 * request-and-approve form that emails the link.
 *
 * A link belongs to the token's creator, exactly as a console link belongs to
 * the admin who made it, so it stops working when that account loses access
 * (DeviceShare::isUsable). The link itself is returned once, at creation.
 */
class DeviceSharesController extends AdminApiController
{
    /** GET /api/v1/devices/{device}/shares — newest first, active ones on top. */
    public function index(Device $device): JsonResponse
    {
        if (! config('cortendesk.share_links')) {
            return $this->disabled();
        }

        $shares = DeviceShare::query()
            ->where('device_id', $device->id)
            ->with(['user', 'device'])
            ->withCount(['sessions as live_viewers' => fn ($q) => $q->live()])
            ->orderByRaw('CASE WHEN revoked_at IS NULL AND expires_at > ? THEN 0 ELSE 1 END', [now()])
            ->latest()
            ->latest('id')
            ->limit(100)
            ->get();

        return $this->ok($shares->map(fn (DeviceShare $s) => $this->serialize($s))->values()->all());
    }

    /**
     * POST /api/v1/devices/{device}/shares — label (required), duration
     * (15m|1h|8h|24h|7d, default 1h), max_viewers (1-10, default 1).
     */
    public function store(Request $request, Device $device): JsonResponse
    {
        if (! config('cortendesk.share_links')) {
            return $this->disabled();
        }

        $data = $request->validate([
            'label' => ['required', 'string', 'max:100'],
            'duration' => ['sometimes', 'string', Rule::in(array_keys(DeviceShare::DURATIONS))],
            'max_viewers' => ['sometimes', 'integer', 'min:1', 'max:'.DeviceShare::MAX_VIEWERS],
        ]);
        $duration = $data['duration'] ?? '1h';
        $maxViewers = $data['max_viewers'] ?? 1;

        if (! $device->canBeControlled()) {
            return $this->fail('This device cannot be controlled, so it cannot be shared.', 422);
        }

        // The link would be dead on arrival otherwise: it is usable only
        // while its owner can see the device (pending devices are hidden).
        $owner = $this->token($request)->user;
        if (! Device::query()->visibleTo($owner)->whereKey($device->id)->exists()) {
            return $this->fail("The token's owner cannot see this device (pending, or outside their groups).", 422);
        }

        $token = DeviceShare::newToken();
        $share = DeviceShare::create([
            'device_id' => $device->id,
            'user_id' => $owner->id,
            'label' => trim($data['label']),
            'token_hash' => $token['hash'],
            'max_viewers' => $maxViewers,
            'expires_at' => now()->addMinutes(DeviceShare::DURATIONS[$duration]),
        ]);

        ConsoleAudit::record('device.share.create', 'Created share link "'.$share->label.'" for device '.$device->rustdesk_id.' (up to '.$maxViewers.' at a time, '.$duration.') (API)', 'device', $device->rustdesk_id);

        $share->setRelation('device', $device)->setRelation('user', $owner);
        $share->live_viewers = 0;

        return $this->created(
            $this->serialize($share) + ['link' => route('share.show').'#'.$token['token']],
            'Share link created. The link is shown only once.',
        );
    }

    /** DELETE /api/v1/devices/{device}/shares/{share} — end a link and its open sessions. */
    public function destroy(Device $device, DeviceShare $share): JsonResponse
    {
        if (! config('cortendesk.share_links')) {
            return $this->disabled();
        }
        if ($share->device_id !== $device->id) {
            return $this->fail('Share not found.', 404);
        }

        if ($share->revoked_at === null) {
            $share->forceFill(['revoked_at' => now()])->save();
            // Open share pages learn it on their next ping and disconnect.
            $share->sessions()->whereNull('ended_at')->update(['ended_at' => now()]);
            ConsoleAudit::record('device.share.revoke', 'Ended share link "'.$share->label.'" for device '.$device->rustdesk_id.' (API)', 'device', $device->rustdesk_id);
        }

        return $this->ok(null, 'Share link ended.');
    }

    private function disabled(): JsonResponse
    {
        return $this->fail('Share links are turned off on this server.', 404);
    }

    private function serialize(DeviceShare $share): array
    {
        $status = match (true) {
            $share->revoked_at !== null => 'ended',
            $share->isExpired() => 'expired',
            $share->isUsable() => 'active',
            default => 'unusable',
        };

        return [
            'id' => $share->id,
            'device_id' => $share->device_id,
            'label' => $share->label,
            'max_viewers' => $share->max_viewers,
            'live_viewers' => (int) ($share->live_viewers ?? 0),
            'status' => $status,
            'expires_at' => $share->expires_at?->toIso8601String(),
            'revoked_at' => $share->revoked_at?->toIso8601String(),
            'last_used_at' => $share->last_used_at?->toIso8601String(),
            'created_at' => $share->created_at?->toIso8601String(),
            'created_by' => $share->user ? ['id' => $share->user->id, 'username' => $share->user->username] : null,
        ];
    }
}
