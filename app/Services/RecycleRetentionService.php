<?php

namespace App\Services;

use App\Models\MediaFile;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Storage;

/**
 * Emptying the Recycle Bin, once an item has sat there long enough.
 *
 * The extension specifies a thirty-day default, and that is what a new
 * installation now gets. An administrator can change it in
 * Settings -> System, including back to 0, which switches automatic
 * purging off entirely. Nothing here runs on its own schedule: the
 * recycle:retention command does, daily at 02:40.
 *
 * A purge is permanent. It removes the stored bytes of every version and
 * the thumbnail, then the record itself, so the only protection an asset
 * has is its deleted_at date.
 */
class RecycleRetentionService
{
    /** The extension's default. 0 means automatic purging is off. */
    public const DEFAULT_DAYS = 30;

    public const DEFAULT_MAX_PER_RUN = 250;

    public static function defaults(): array
    {
        return ['retention_days' => self::DEFAULT_DAYS, 'max_per_run' => self::DEFAULT_MAX_PER_RUN];
    }

    public function run(): array
    {
        $settings = SystemSetting::valueFor('recycle.retention', self::defaults());
        $days = (int) ($settings['retention_days'] ?? self::DEFAULT_DAYS);

        if ($days <= 0) return ['enabled' => false, 'purged' => 0];

        $items = MediaFile::onlyTrashed()
            ->with('versions')
            ->where('deleted_at', '<', now()->subDays($days))
            ->limit(max(1, (int) ($settings['max_per_run'] ?? self::DEFAULT_MAX_PER_RUN)))
            ->get();

        $purged = 0;
        foreach ($items as $file) {
            $this->removeStoredBytes($file);
            $file->forceDelete();
            $purged++;
        }

        $settings['last_run_at'] = now()->toIso8601String();
        SystemSetting::put('recycle.retention', $settings);

        return ['enabled' => true, 'purged' => $purged];
    }

    /**
     * Every version's file plus the thumbnail. Referenced assets whose path
     * is a URL live somewhere else and are left alone.
     */
    private function removeStoredBytes(MediaFile $file): void
    {
        $paths = $file->versions->pluck('file_path')->all();
        $paths[] = $file->thumbnail_path;

        $ours = array_values(array_unique(array_filter(
            $paths,
            fn ($path) => $path && !str_starts_with((string) $path, 'http')
        )));

        if ($ours) Storage::disk('media')->delete($ours);
    }
}
