<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FolderTemplate extends Model
{
    protected $fillable = ['department_id', 'name', 'description', 'structure', 'is_active', 'created_by'];

    protected $casts = ['structure' => 'array', 'is_active' => 'boolean'];

    public function department() { return $this->belongsTo(Department::class); }

    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}
