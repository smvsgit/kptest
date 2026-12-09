<?php

namespace App\Services;

use App\Models\MasterDataValue;
use App\Models\MediaFile;
use App\Models\SystemSetting;
use App\Services\WorkspaceService;

/**
 * The mandatory-metadata rule, in one place.
 *
 * It used to be enforced only at upload, which meant a batch of two hundred
 * photographs could not be stored at all until each one had been described.
 * The requirement is really about what may appear in the library, not about
 * what may be stored, so it is now checked when an asset is made active. An
 * undescribed upload lands as a draft and is described afterwards, one file,
 * a selection, or a whole folder at a time.
 */
class MetadataRequirementService
{
    /**
     * Catalogue keys, not English. These names are read back to a user when an
     * asset is refused or held as a draft, so they follow the request locale.
     * ui.fields.* is the same list the React forms label their inputs with.
     */
    public const LABELS = [
        'year' => 'ui.fields.year',
        'country_id' => 'ui.fields.country',
        'state_id' => 'ui.fields.state',
        'city_id' => 'ui.fields.city',
        'mandir_id' => 'ui.fields.mandir',
        'event_id' => 'ui.fields.event',
        'person_id' => 'ui.fields.person',
        'language_id' => 'ui.fields.language',
        'media_type_id' => 'ui.fields.media_type',
        'description' => 'ui.access.description',
    ];

    public function settings(): array
    {
        return SystemSetting::valueFor('metadata.settings', []);
    }

    /**
     * The fields an administrator has made mandatory.
     *
     * A workspace may require a different set; that is one of the things the
     * December review meant by independent schemas (F25). Pass the department
     * an asset belongs to and its workspace answers first; leave it out and
     * the system-wide list applies, which is what a portal with one workspace
     * has always done.
     */
    public function requiredFields(?array $settings = null, ?int $departmentId = null): array
    {
        $settings ??= $this->settings();
        $required = $settings['required_fields'] ?? [];

        if ($departmentId !== null) {
            $required = app(WorkspaceService::class)->requiredFields($departmentId, $required);
        }

        if (($settings['person_required'] ?? false) && !in_array('person_id', $required, true)) {
            $required[] = 'person_id';
        }
        return array_values(array_unique($required));
    }

    /** Human labels for the required fields an array of values does not fill. */
    public function missingFromValues(array $values, ?array $settings = null, ?int $departmentId = null): array
    {
        $missing = [];
        foreach ($this->requiredFields($settings, $departmentId) as $field) {
            if (blank($values[$field] ?? null)) $missing[] = isset(self::LABELS[$field]) ? __(self::LABELS[$field]) : $field;
        }
        return $missing;
    }

    /** Human labels for what a stored asset is still missing. */
    public function missingFor(MediaFile $media, ?array $settings = null): array
    {
        $departmentId = $media->department_id ? (int) $media->department_id : null;
        $values = [];
        foreach ($this->requiredFields($settings, $departmentId) as $field) $values[$field] = $media->{$field};
        return $this->missingFromValues($values, $settings, $departmentId);
    }

    /** Which required field is backed by which master list. */
    private const MASTER_LISTS = [
        'country_id' => 'country', 'state_id' => 'state', 'city_id' => 'city',
        'mandir_id' => 'mandir', 'event_id' => 'event', 'person_id' => 'person',
        'language_id' => 'language', 'media_type_id' => 'media_type',
    ];

    /**
     * Required fields whose list has nothing in it to choose.
     *
     * The 8 December review walked into this: publication correctly asked for
     * Year, Event, City and Language, and the Event and City lists were empty,
     * so there was no way to answer it (F11). "Event is missing" and "nobody
     * has created any events yet" are different problems and the person being
     * stopped is the only one who cannot tell them apart.
     *
     * @return array<string,string> field label => master list type
     */
    public function emptyListsFor(array $missingFields = [], ?array $settings = null): array
    {
        $fields = $missingFields ?: $this->requiredFields($settings);
        $empty = [];

        foreach ($fields as $field) {
            $type = self::MASTER_LISTS[$field] ?? null;
            if (!$type) continue;

            $exists = MasterDataValue::query()->where('type', $type)->where('is_active', true)->exists();
            if (!$exists) $empty[isset(self::LABELS[$field]) ? __(self::LABELS[$field]) : $field] = $type;
        }

        return $empty;
    }

    /** True when the asset carries everything needed to appear in the library. */
    public function isDescribed(MediaFile $media): bool
    {
        return $this->missingFor($media) === [];
    }
}
