<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One file or folder found inside an approved scope.
 *
 * A catalogue entry, not a copy: a name, a path, an id and a size, so the
 * portal can list it, search it and link to it. The bytes never leave the
 * connector, which is what reference-only means.
 */
class IntegrationScopeItem extends Model
{
    protected $fillable = [
        'integration_scope_id', 'remote_id', 'parent_remote_id', 'name', 'path',
        'mime_type', 'is_folder', 'size', 'web_url', 'modified_at', 'indexed_at',
    ];

    protected $casts = [
        'is_folder' => 'boolean',
        'modified_at' => 'datetime',
        'indexed_at' => 'datetime',
    ];

    public function scope() { return $this->belongsTo(IntegrationScope::class, 'integration_scope_id'); }
}
