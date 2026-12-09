<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Member and External Member (F26).
 *
 * The review found the role picker still offering only the four roles of
 * v01.00 while the extension describes a Member and an External Member. They
 * are added here as built-in portal roles.
 *
 * Member is what Viewer has always been, named as the extension names it.
 * Viewer is left in place: existing accounts carry it, and renaming a role
 * out from under them is how audit history stops matching the people in it.
 *
 * External Member is the new behaviour, and it is a subtraction rather than
 * an addition. An external member reaches nothing by department, nothing by
 * policy and nothing by request; only what has been explicitly shared with
 * them. That rule lives in MediaAccessService and SharingService - this
 * migration only makes the role selectable.
 *
 * Note for PostgreSQL: users.role carried a CHECK constraint from v01.00 that
 * had to be dropped before Department Admin and Department Operator could be
 * stored at all (see 2026_12_05_000200). It is dropped again here, defensively
 * - a restore from an old dump would bring it back, and it would reject both
 * of these roles exactly as it rejected the last two.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
        }

        $roles = [
            'member' => [
                'name' => 'Member',
                'pages' => ['browse' => true, 'upload' => false, 'access' => true, 'reports' => true, 'integrations' => false, 'guide' => true, 'settings' => false],
            ],
            'external-member' => [
                'name' => 'External Member',
                // Nothing but the library screen and the guide. There is no
                // access-request route for them: they are shared with.
                'pages' => ['browse' => true, 'upload' => false, 'access' => false, 'reports' => false, 'integrations' => false, 'guide' => true, 'settings' => false],
            ],
        ];

        $permissions = ['upload' => false, 'delete' => false, 'manage_policy' => false, 'manage_lifecycle' => false, 'review_access' => false, 'manage_categories' => false, 'ai_tagging' => false];

        foreach ($roles as $slug => $role) {
            if (DB::table('portal_roles')->where('slug', $slug)->exists()) continue;

            DB::table('portal_roles')->insert([
                'name' => $role['name'],
                'slug' => $slug,
                'base_role' => $slug,
                'is_builtin' => true,
                'is_active' => true,
                'permissions' => json_encode($permissions),
                'page_access' => json_encode($role['pages']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Only where nobody holds them, so a rollback cannot orphan accounts.
        foreach (['member', 'external-member'] as $slug) {
            if (DB::table('users')->where('role', $slug)->exists()) continue;
            DB::table('portal_roles')->where('slug', $slug)->where('is_builtin', true)->delete();
        }
    }
};
