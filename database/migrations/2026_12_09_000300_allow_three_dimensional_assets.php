<?php

use App\Models\SystemSetting;
use App\Services\MediaTypeService;
use Illuminate\Database\Migrations\Migration;

/**
 * 3D files may be uploaded.
 *
 * The 8 December review found a .blend refused at preflight: the extension
 * baseline asks for basic 3D support and the upload policy had never heard of
 * it (F31). The new installation default now includes the common 3D and scene
 * extensions, and this brings an existing installation along.
 *
 * Only an allowed-extensions list that nobody has edited is touched. Where an
 * administrator has set their own list, that is a decision about what may be
 * uploaded and the migration leaves it alone; the extensions can be added in
 * Settings. Widening a logical group must never quietly widen upload policy,
 * which is what the review asked to avoid.
 */
return new class extends Migration
{
    /** The allowed list exactly as it shipped before 3D was added. */
    private const PREVIOUS_DEFAULTS = [
        'mp4','mov','avi','mkv','webm','flv','wmv','m4v','3gp',
        'jpg','jpeg','png','webp','gif','svg','bmp','tiff','tif','ico','heic','heif','avif','raw',
        'mp3','wav','aac','ogg','m4a','flac','wma','opus',
        'pdf','doc','docx','xls','xlsx','ppt','pptx','txt','csv','rtf','zip','rar','7z',
    ];

    public function up(): void
    {
        $settings = SystemSetting::valueFor('upload.settings', []);
        $allowed = $settings['allowed_extensions'] ?? null;

        // Absent means the installation is running on defaults, which already
        // include 3D now. Nothing to do.
        if (!is_array($allowed)) return;

        $current = array_map(fn ($ext) => strtolower(trim((string) $ext)), $allowed);
        sort($current);
        $previous = self::PREVIOUS_DEFAULTS;
        sort($previous);

        if ($current !== $previous) return; // somebody chose this list; leave it

        $settings['allowed_extensions'] = array_values(array_unique(array_merge(
            $allowed,
            (new MediaTypeService)->modelExtensions()
        )));

        SystemSetting::put('upload.settings', $settings);
    }

    public function down(): void
    {
        // Not reversed. Removing extensions would refuse assets that have
        // since been uploaded, and the list is an administrator's to set.
    }
};
