<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PortalRole extends Model
{
    /**
     * The base roles the portal knows, in order of reach.
     *
     * This used to be written out in four separate places - the role picker,
     * the user endpoint, the role management endpoint and the XLSX import -
     * and the December review found the picker offering the v01.00 four while
     * the extension described a Member and an External Member. One list now,
     * so a role cannot be addable in one screen and unknown in the next.
     */
    public const BASE_ROLES = ['super-admin', 'department-admin', 'department-operator', 'member', 'viewer', 'external-member'];

    protected $fillable = ['name','slug','base_role','is_builtin','is_active','permissions','page_access','settings_access','created_by'];

    protected function casts(): array
    {
        return [
            'is_builtin'=>'boolean',
            'is_active'=>'boolean',
            'permissions'=>'array',
            'page_access'=>'array',
            'settings_access'=>'array',
        ];
    }

    public function users(){return $this->hasMany(User::class);}
    public function mediaFiles(){return $this->belongsToMany(MediaFile::class,'media_file_role')->withTimestamps();}
    public function groups(){return $this->hasMany(UserGroup::class);}
}
