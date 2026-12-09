<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A workspace: a set of departments with its own rules (F25).
 *
 * What a workspace may decide for itself lives in `settings`, and every one
 * of those keys falls back to the system-wide answer when the workspace has
 * not set it. That matters: an installation with one workspace behaves
 * exactly as it did before workspaces existed, and a second workspace starts
 * by inheriting rather than by being empty.
 */
class Workspace extends Model
{
    /** The keys a workspace may answer for itself, and what they govern. */
    public const SETTING_KEYS = [
        'required_fields',   // the metadata schema assets must satisfy
        'vocabulary',        // the search dictionary
        'ai_provider_id',    // which AI service this workspace uses
        'retention_days',    // how long the Recycle Bin keeps an item
        'connector_ids',     // which integration connections it may use
        'default_policy',    // the access policy a new asset starts with
    ];

    protected $fillable = ['name', 'slug', 'description', 'is_active', 'is_default', 'owner_user_id', 'settings'];

    protected $casts = ['is_active' => 'boolean', 'is_default' => 'boolean', 'settings' => 'array'];

    public function departments() { return $this->hasMany(Department::class); }

    public function owner() { return $this->belongsTo(User::class, 'owner_user_id'); }

    public function members() { return $this->hasMany(WorkspaceMember::class); }

    /** What this workspace sets itself, with anything unknown dropped. */
    public function ownSettings(): array
    {
        $settings = [];
        foreach ((array) ($this->settings ?? []) as $key => $value) {
            if (in_array($key, self::SETTING_KEYS, true) && $value !== null && $value !== '') $settings[$key] = $value;
        }

        return $settings;
    }
}
