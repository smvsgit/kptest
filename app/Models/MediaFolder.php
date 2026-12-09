<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A folder in the library.
 *
 * Beyond the tree itself a folder carries two things that matter to the
 * assets inside it: `folder_role` says what it is within a project (project,
 * stage, scene) and `context` is what it contributes to everything beneath -
 * the year, the project name, the Azure ID, the stage or the scene. Both are
 * set by a template, or by hand, and read by FolderContextService.
 */
class MediaFolder extends Model
{
    protected $fillable = [
        'department_id', 'parent_id', 'name', 'description', 'is_active', 'created_by',
        'folder_role', 'context', 'template_id',
    ];

    protected $casts = ['is_active' => 'boolean', 'context' => 'array'];

    public function parent() { return $this->belongsTo(self::class, 'parent_id'); }

    public function children() { return $this->hasMany(self::class, 'parent_id'); }

    public function files() { return $this->hasMany(MediaFile::class, 'folder_id'); }

    public function template() { return $this->belongsTo(FolderTemplate::class, 'template_id'); }
}
