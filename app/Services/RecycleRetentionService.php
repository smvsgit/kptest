<?php

namespace App\Services;

use App\Models\MediaFile;
use App\Models\SystemSetting;
use App\Models\Workspace;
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
        $workspaces = app(WorkspaceService::class);

        // A workspace may keep things longer or shorter than the portal does,
        // so the system answer being 0 no longer ends the run: a workspace
        // that has set its own period still has one. (Review F25.)
        $longest = $days;
        foreach (Workspace::query()->get() as $workspace) {
            $own = (int) ($workspace->ownSettings()['retention_days'] ?? 0);
            if ($own > 0) $longest = max($longest, $own);
        }

        if ($longest <= 0) return ['enabled' => false, 'purged' => 0];

        // The shortest possible period decides what is even worth looking at;
        // each candidate is then measured against its own workspace.
        $shortest = $days > 0 ? $days : PHP_INT_MAX;
        foreach (Workspace::query()->get() as $workspace) {
            $own = (int) ($workspace->ownSettings()['retention_days'] ?? 0);
            if ($own > 0) $shortest = min($shortest, $own);
        }
        if ($shortest === PHP_INT_MAX) $shortest = $longest;

        $items = MediaFile::onlyTrashed()
            ->with('versions')
            ->where('deleted_at', '<', now()->subDays($shortest))
            ->limit(max(1, (int) ($settings['max_per_run'] ?? self::DEFAULT_MAX_PER_RUN)))
            ->get();

        $purged = 0;
        foreach ($items as $file) {
            $own = $workspaces->retentionDays($file->department_id ? (int) $file->department_id : null);
            // 0 in a workspace means that workspace purges nothing.
            if ($own <= 0 || $file->deleted_at->isAfter(now()->subDays($own))) continue;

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
