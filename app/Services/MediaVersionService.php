<?php

namespace App\Services;

use App\Jobs\ProcessMediaFile;
use App\Models\MediaFile;
use App\Models\MediaFileVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class MediaVersionService
{
    public function replaceWithUpload(MediaFile $media, UploadedFile $upload, User $user, string $changeNote): MediaFileVersion
    {
        $ext = strtolower($upload->getClientOriginalExtension());
        $path = $upload->storeAs("uploads/{$media->type}s", Str::uuid().'.'.$ext, 'media');
        if (!$path) throw new RuntimeException('Could not store the new version.');

        try {
            return $this->promotePath($media, $path, $upload->getClientOriginalName(), (int) $upload->getSize(), $upload->getMimeType(), $user, $changeNote);
        } catch (\Throwable $e) {
            Storage::disk('media')->delete($path);
            throw $e;
        }
    }


    public function promoteExistingPath(MediaFile $media, string $path, string $originalName, int $size, ?string $mime, User $user, string $changeNote): MediaFileVersion
    {
        return $this->promotePath($media, $path, $originalName, $size, $mime, $user, $changeNote);
    }

    public function restoreVersion(MediaFile $media, MediaFileVersion $source, User $user, ?string $note = null): MediaFileVersion
    {
        if ($source->media_file_id !== $media->id) throw new RuntimeException('Version does not belong to this asset.');
        $disk = Storage::disk('media');
        if (!$disk->exists($source->file_path)) throw new RuntimeException('Historical version bytes are missing from storage.');

        $ext = strtolower(pathinfo($source->original_name ?: $source->file_path, PATHINFO_EXTENSION));
        $newPath = "uploads/{$media->type}s/".Str::uuid().($ext ? '.'.$ext : '');
        if (!$disk->copy($source->file_path, $newPath)) throw new RuntimeException('Could not restore version bytes.');

        try {
            return $this->promotePath(
                $media,
                $newPath,
                $source->original_name,
                (int) $source->size,
                $source->mime_type,
                $user,
                $note ?: "Restored from version {$source->version_number}.",
                $source->id
            );
        } catch (\Throwable $e) {
            $disk->delete($newPath);
            throw $e;
        }
    }

    /**
     * The asset filename convention ends with the version it is:
     * YYYY_AzureTicketNumber_AssetName_V#.
     *
     * Restoring version 1 copies version 1's bytes forward as a new version 3,
     * and it used to carry version 1's name with it - so the library, the
     * download and an agent all showed "_V1" for something the portal called
     * version 3 (review F22). Where a name follows the convention, the suffix
     * now says which version it actually is.
     *
     * A name that does not follow the convention is left exactly as it is.
     * Nothing is renamed on disk: file_path is a uuid and never the name.
     */
    public static function nameForVersion(string $name, int $version): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -(strlen($extension) + 1));

        $count = 0;
        $renamed = preg_replace('/_[Vv]\d+$/', '_V'.$version, $stem, 1, $count);
        if (!$count) return $name;

        return $extension === '' ? $renamed : $renamed.'.'.$extension;
    }

    /** Image dimensions read straight from the stored bytes; null when unavailable. */
    private function measureResolution(?string $type, string $path): ?string
    {
        if ($type !== 'image') return null;
        $disk = Storage::disk('media');
        if (!$disk->exists($path)) return null;
        $size = @getimagesize($disk->path($path));
        return $size && !empty($size[0]) && !empty($size[1]) ? $size[0].'x'.$size[1] : null;
    }

    private function promotePath(MediaFile $media, string $path, string $originalName, int $size, ?string $mime, User $user, string $changeNote, ?int $restoredFrom = null): MediaFileVersion
    {
        $oldThumbnail = $media->thumbnail_path;
        $version = DB::transaction(function () use ($media, $path, $originalName, $size, $mime, $user, $changeNote, $restoredFrom) {
            /** @var MediaFile $locked */
            $locked = MediaFile::query()->whereKey($media->id)->lockForUpdate()->firstOrFail();
            $current = max(1, (int) $locked->current_version);

            // An asset that carries no row for the version it is on would lose
            // its original here: the file it is being replaced with takes over
            // file_path, and nothing would point at the bytes left behind.
            // Record what is being superseded before superseding it. (F11.)
            if ($locked->file_path && !$locked->versions()->where('version_number', $current)->exists()) {
                $locked->versions()->create([
                    'version_number' => $current,
                    'original_name' => $locked->name,
                    'file_path' => $locked->file_path,
                    'size' => $locked->size,
                    'checksum_sha256' => $locked->checksum_sha256,
                    'change_note' => 'Initial upload.',
                    'changed_by' => $locked->uploaded_by,
                ]);
            }

            $next = $current + 1;

            $versionName = $originalName ? self::nameForVersion($originalName, $next) : $originalName;

            $version = $locked->versions()->create([
                'version_number' => $next,
                'original_name' => $versionName,
                'file_path' => $path,
                'size' => $size,
                'mime_type' => $mime,
                'change_note' => $changeNote,
                'changed_by' => $user->id,
                'restored_from_version_id' => $restoredFrom,
            ]);

            $locked->forceFill([
                'current_version' => $next,
                // The asset now *is* the new file, so it carries the new file's
                // name. Keeping the superseded name made the library disagree
                // with what a download actually produced.
                'name' => $versionName ?: $locked->name,
                'file_path' => $path,
                'size' => $size,
                'thumbnail_path' => null,
                'checksum_sha256' => null,
                'duplicate_of_id' => null,
                // Measure the picture now rather than blanking it and waiting
                // for the queue. Where no worker runs, the old code left every
                // replaced asset reading "N/A" for good.
                'resolution' => $this->measureResolution($locked->type, $path),
                'technical_metadata' => null,
                'processing_status' => 'pending',
            ])->save();

            return $version;
        });

        if ($oldThumbnail && !str_starts_with($oldThumbnail, 'http')) Storage::disk('media')->delete($oldThumbnail);
        ProcessMediaFile::dispatch($media->id);
        return $version;
    }
}
