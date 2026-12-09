<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person who may reach a device from the self-service page (/my),
 * identified by Entra object ID (entra_oid). email (what IT typed or picked),
 * upn, mail and display_name are labels only: /my matches entra_oid and
 * nothing else, so a row not yet resolved (entra_oid null) grants nothing.
 * A device may have several, and a person several devices. Not a console
 * account. Changed only through App\Services\RemoteOwners.
 */
class DeviceRemoteOwner extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['device_id', 'entra_oid', 'email', 'upn', 'mail', 'display_name', 'resolved_at'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    /** The form's identity for this row: the object ID, else the email of an unresolved row. */
    public function ownerKey(): string
    {
        return $this->entra_oid ?: 'email:'.$this->email;
    }

    /** "Display Name (mail)", or the email. */
    public function label(): string
    {
        $address = $this->mail ?: $this->upn ?: $this->email;

        return $this->display_name ? $this->display_name.' ('.$address.')' : (string) $address;
    }
}
