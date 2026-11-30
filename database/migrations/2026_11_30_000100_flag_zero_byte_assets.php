<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The 0-byte assets that were stored before uploads refused them.
 *
 * The October review found an empty image listed as an active asset. v19.00
 * closed the door - an empty file is now rejected at upload with "This file is
 * empty (0 bytes) and cannot be stored" - but the rows already in the library
 * were left alone, and the 18 November recheck said so: "Existing asset #26 is
 * still 0 B, labelled active, and fails preview with decoded width 0."
 *
 * An asset with no bytes cannot be previewed, downloaded or thumbnailed. It is
 * not active; calling it active is the portal telling a user something untrue.
 * So it is marked failed, which is what every other unreadable asset is marked,
 * and the screens that filter on that will treat it like the rest.
 *
 * Nothing is deleted. The row, its metadata and its version history stay
 * exactly where they are, so an administrator can replace the file with a real
 * one and the asset carries on - which is the whole point of not deleting it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('media_files')) return;

        DB::table('media_files')
            ->whereNull('deleted_at')
            ->where('size', '<=', 0)
            ->where('processing_status', '!=', 'failed')
            ->update([
                'processing_status' => 'failed',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Deliberately not reversed: an asset with no bytes was never ready,
        // and putting that label back would restore the untruth.
    }
};
