<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One explicit share: this asset or folder, to this person or group.
 *
 * A share is not a policy change. Public / Protected / Private still say what
 * the library as a whole may see; a share names one thing and one recipient,
 * and the asset itself is untouched by it.
 *
 * `permission` may be 'none', which is how a child overrides a share it would
 * otherwise inherit from a folder: the folder is shared, this one file is
 * not. Saying so explicitly is clearer than asking someone to restructure
 * their folders around a sharing decision.
 */
class MediaShare extends Model
{
    public const PERMISSIONS = ['none', 'view', 'download'];

    public const TYPES = ['file', 'folder'];

    protected $fillable = [
        'shareable_type', 'shareable_id', 'user_id', 'user_group_id',
        'permission', 'expires_at', 'note', 'created_by',
    ];

    protected $casts = ['expires_at' => 'datetime'];

    public function user() { return $this->belongsTo(User::class); }

    public function group() { return $this->belongsTo(UserGroup::class, 'user_group_id'); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }

    /** Shares that have not run out. */
    public function scopeLive($query)
    {
        return $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
