<?php

use App\Models\SystemSetting;
use App\Services\RecycleRetentionService;
use Illuminate\Database\Migrations\Migration;

/**
 * The Recycle Bin kept everything for ever.
 *
 * retention_days shipped as 0, which switches automatic purging off, and the
 * 8 December review recorded the gap: the extension specifies a thirty-day
 * default under organisation control. Management has now approved it.
 *
 * Only a setting that is absent or still at the old 0 is changed. An
 * administrator who deliberately chooses 0 later keeps it, because this runs
 * once and never looks again.
 *
 * Nothing is deleted here. The daily recycle:retention command does the
 * purging, and from the next run it will remove items that have been in the
 * bin for more than thirty days.
 */
return new class extends Migration
{
    public function up(): void
    {
        $current = SystemSetting::valueFor('recycle.retention', []);

        if (($current['retention_days'] ?? 0) > 0) return;

        SystemSetting::put('recycle.retention', array_replace(
            RecycleRetentionService::defaults(),
            $current,
            ['retention_days' => RecycleRetentionService::DEFAULT_DAYS]
        ));
    }

    public function down(): void
    {
        // Deliberately not reversed. Going back to 0 would be a policy change,
        // and it is one an administrator can make in Settings -> System.
    }
};
