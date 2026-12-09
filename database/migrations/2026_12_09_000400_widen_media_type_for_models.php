<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * media_files.type stops being an enumeration of four kinds.
 *
 * It was created as enum('image','video','audio','document'), so adding 3D
 * support (review F31) would have been refused by the database itself, whatever
 * the application said. Which is the second time this exact shape has bitten:
 * v20.00 found users.role carrying a stale CHECK that made Department Admin
 * unstorable on PostgreSQL, left behind because ->change() does not drop one.
 *
 * So this does it the way that works on every engine the portal runs on, and
 * drops the PostgreSQL constraint by name rather than hoping.
 *
 * Validation moves to the application, where MediaTypeService::TYPES is the
 * list and an administrator can regroup extensions without a migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // On PostgreSQL an enum column is a varchar plus a CHECK, and
            // changing the column leaves the CHECK in place.
            DB::statement('ALTER TABLE media_files DROP CONSTRAINT IF EXISTS media_files_type_check');
            DB::statement('ALTER TABLE media_files ALTER COLUMN type TYPE VARCHAR(32)');

            return;
        }

        Schema::table('media_files', function (Blueprint $table) {
            $table->string('type', 32)->change();
        });
    }

    public function down(): void
    {
        // Deliberately not reversed. Putting the enumeration back would refuse
        // every 3D asset uploaded since, and the whole point of the change is
        // that the list of kinds is no longer the database's business.
    }
};
