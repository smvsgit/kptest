<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finish, on PostgreSQL, what 2026_09_06_000100 set out to do.
 *
 * v01.00 declared users.role as an ENUM of super-admin / admin / uploader /
 * viewer. v02.00 replaced it with a plain string and said why:
 *
 *   "v02.00 moves role validation to the application layer so future role
 *    additions do not require destructive ENUM alterations on MariaDB/MySQL."
 *
 * On MariaDB, changing the column to VARCHAR takes the enumeration with it and
 * that is the end of it. On PostgreSQL an ENUM is a VARCHAR plus a CHECK
 * constraint, and `->change()` rewrote the column while leaving
 * users_role_check exactly as it was - still naming the four v01.00 roles.
 *
 * So on PostgreSQL the column has been quietly rejecting the two roles that
 * very same migration creates. Assigning anyone department-admin or
 * department-operator fails with a check violation. It was never seen because
 * production runs MariaDB; it surfaced the moment the portal was pointed at a
 * PostgreSQL 18 cluster matching the DB01 baseline.
 *
 * The constraint is dropped rather than rebuilt with today's four roles, so
 * both engines behave the same way and role validation stays where v02.00 put
 * it: in the application (RoleManagementController::BASE_ROLES and the
 * Rule::in checks on every endpoint that writes a role).
 *
 * media_files_type_check is deliberately left alone. That enumeration was
 * never widened, image/video/audio/document is still the whole of it, and the
 * database is welcome to go on enforcing it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || !Schema::hasTable('users')) return;

        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
    }

    public function down(): void
    {
        // Not restored. Putting it back would reject the roles the portal has
        // used since v02.00, which is the defect this removes.
    }
};
