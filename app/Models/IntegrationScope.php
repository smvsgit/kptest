<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One approved folder on a connector, and what the portal may see of it.
 *
 * A scope is an approval, written down. Nothing outside it is indexed, nothing
 * outside it is searched, and removing it removes everything it indexed - so
 * withdrawing access is one action, not a cleanup exercise.
 */
class IntegrationScope extends Model
{
    protected $fillable = [
        'integration_connection_id', 'remote_id', 'name', 'path',
        'include_in_search', 'is_active', 'item_count', 'last_indexed_at', 'last_error', 'created_by',
    ];

    protected $casts = [
        'include_in_search' => 'boolean',
        'is_active' => 'boolean',
        'last_indexed_at' => 'datetime',
    ];

    public function connection() { return $this->belongsTo(IntegrationConnection::class, 'integration_connection_id'); }

    public function items() { return $this->hasMany(IntegrationScopeItem::class); }

    /** Scopes that are switched on and that search is allowed to reach. */
    public function scopeSearchable($query)
    {
        return $query->where('is_active', true)->where('include_in_search', true);
    }
}
