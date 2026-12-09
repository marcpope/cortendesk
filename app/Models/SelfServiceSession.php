<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One connect from the self-service page (/my) to one device, like a share
 * link's viewer session but never shown or reusable. The page pings while it
 * is open; every ping re-checks the person's Access token, the device's owner
 * and its remote flag, and ends the session when any of them fails.
 */
class SelfServiceSession extends Model
{
    /** The page pings this often (seconds). */
    public const PING_SECONDS = 30;

    /** A session is live while its last ping is younger than this. */
    public const LIVE_SECONDS = 90;

    public $timestamps = false;

    protected $fillable = [
        'device_id', 'email', 'entra_oid', 'key_hash', 'ip', 'country', 'user_agent',
        'started_at', 'last_seen_at', 'expires_at', 'ended_at', 'end_reason',
    ];

    protected $hidden = ['key_hash'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'expires_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('ended_at')
            ->where('expires_at', '>', now())
            ->where('last_seen_at', '>', now()->subSeconds(self::LIVE_SECONDS));
    }

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }

    public function end(string $reason): void
    {
        if ($this->ended_at === null) {
            $this->forceFill(['ended_at' => now(), 'end_reason' => mb_substr($reason, 0, 40)])->save();
        }
    }
}
