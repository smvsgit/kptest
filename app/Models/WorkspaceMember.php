<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Who belongs to a workspace, and in what capacity.
 *
 * `membership` is about the workspace, not about the portal: a Department
 * Admin may be an ordinary member of a workspace they do not run, and an
 * external member is default-deny everywhere until something is shared with
 * them. The portal role still decides what a person may do at all; the
 * membership decides where.
 */
class WorkspaceMember extends Model
{
    public const MEMBERSHIPS = ['owner', 'admin', 'member', 'external'];

    protected $fillable = ['workspace_id', 'user_id', 'membership', 'added_by'];

    public function workspace() { return $this->belongsTo(Workspace::class); }

    public function user() { return $this->belongsTo(User::class); }
}
