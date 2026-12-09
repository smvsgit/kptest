<?php

namespace App\Services;

use App\Models\SystemSetting;

/**
 * Which logical kind a file is: image, video, audio, model or document.
 *
 * This answer used to be written out in five separate places - two upload
 * controllers, two version controllers and the MCP tools - each with its own
 * copy of the extension lists. They had already drifted, and adding a kind
 * meant finding all five. The 8 December review asked for 3D support and
 * configurable logical grouping (F31), which is the same request read twice:
 * the groups have to come from one place before they can come from settings.
 *
 * An administrator can move an extension between groups, or add one, in
 * Settings. Changing the grouping does not change what may be uploaded - the
 * allowed-extensions list is a separate control and is deliberately left
 * alone, so widening a group cannot quietly widen the upload policy.
 */
class MediaTypeService
{
    public const SETTING = 'media.types';

    /** The kinds the portal understands. Browse, filters and MCP use these. */
    public const TYPES = ['image', 'video', 'audio', 'model', 'document'];

    public const DEFAULT_GROUPS = [
        'video' => ['mp4', 'mov', 'avi', 'mkv', 'webm', 'flv', 'wmv', 'm4v', '3gp'],
        'image' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'bmp', 'tiff', 'tif', 'ico', 'heic', 'heif', 'avif', 'raw'],
        'audio' => ['mp3', 'wav', 'aac', 'ogg', 'm4a', 'flac', 'wma', 'opus'],

        // 3D and scene files. They are stored and served like any other asset
        // and are deliberately not previewed: a rich 3D viewer is a later
        // phase, and calling an unviewable file a document was the thing that
        // made the portal look as though it could not hold one at all.
        'model' => ['blend', 'fbx', 'obj', 'stl', 'gltf', 'glb', 'dae', '3ds', 'usdz', 'abc', 'ply'],
    ];

    /** @return array<string,array<int,string>> */
    public function groups(): array
    {
        $saved = SystemSetting::valueFor(self::SETTING, []);
        $groups = [];

        foreach (self::DEFAULT_GROUPS as $type => $extensions) {
            $groups[$type] = array_values(array_unique(array_map(
                fn ($ext) => strtolower(ltrim(trim((string) $ext), '.')),
                is_array($saved[$type] ?? null) ? $saved[$type] : $extensions
            )));
        }

        return $groups;
    }

    /**
     * The kind a filename belongs to.
     *
     * Anything unrecognised is a document, which is what the portal has always
     * done and keeps a new file type from being refused outright.
     */
    public function forFilename(?string $filename): string
    {
        return $this->forExtension(pathinfo((string) $filename, PATHINFO_EXTENSION));
    }

    public function forExtension(?string $extension): string
    {
        $ext = strtolower(ltrim(trim((string) $extension), '.'));
        if ($ext === '') return 'document';

        foreach ($this->groups() as $type => $extensions) {
            if (in_array($ext, $extensions, true)) return $type;
        }

        return 'document';
    }

    /** Extensions that are a 3D model, whether or not uploading one is allowed. */
    public function modelExtensions(): array
    {
        return $this->groups()['model'] ?? [];
    }
}
