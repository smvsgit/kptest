<?php

namespace App\Services;

use App\Models\MediaFile;
use App\Models\MediaFolder;

/**
 * What a folder tells the assets inside it (F29).
 *
 * The 8 December review found uploads landing with a blank year and no
 * project context until someone described them by hand, even though the
 * folder they went into said exactly which project, stage and scene they
 * belonged to. The information was there; nothing carried it across.
 *
 * Context is resolved by walking from the asset's folder up to the root and
 * merging, nearest first. A scene folder says "scene"; the stage above it
 * says "stage"; the project root says year, project and Azure ID. A folder
 * that sets nothing is simply transparent.
 *
 * For roots made before templates existed there is a fallback: a name that
 * follows the 7 December convention is read for year, project and Azure ID.
 * That is a courtesy for existing trees, not the mechanism - the review was
 * explicit that folder-name parsing is not a substitute for stored context,
 * and anything a template creates carries its context in the row.
 */
class FolderContextService
{
    /** The keys an asset can inherit, and where each one lands. */
    public const KEYS = ['year', 'project', 'azure_id', 'stage', 'scene'];

    public function __construct(private ProjectNamingService $naming) {}

    /** @var array<int,array<string,string>> resolved per request */
    private array $cache = [];

    /**
     * The merged context for one folder.
     *
     * @return array<string,string>
     */
    public function forFolder(?MediaFolder $folder): array
    {
        if (!$folder) return [];
        if (isset($this->cache[$folder->id])) return $this->cache[$folder->id];

        $chain = [];
        $node = $folder;
        for ($depth = 0; $node && $depth < 20; $depth++) {
            $chain[] = $node;
            $node = $node->parent;
        }

        // Furthest ancestor first, so a nearer folder overwrites it.
        $context = [];
        foreach (array_reverse($chain) as $ancestor) {
            foreach ($this->contextOf($ancestor) as $key => $value) {
                if ((string) $value !== '') $context[$key] = (string) $value;
            }
        }

        return $this->cache[$folder->id] = $context;
    }

    /**
     * What this one folder contributes, before anything above it is merged.
     *
     * @return array<string,string>
     */
    public function contextOf(MediaFolder $folder): array
    {
        $stored = [];
        foreach ((array) ($folder->context ?? []) as $key => $value) {
            $key = strtolower((string) $key);
            if (in_array($key, self::KEYS, true) && (string) $value !== '') $stored[$key] = (string) $value;
        }

        if ($stored !== []) return $stored;

        // Nothing stored. A top-level folder whose name follows the convention
        // can still say what project it is - older trees predate templates.
        if ($folder->parent_id === null) return $this->fromName((string) $folder->name);

        return [];
    }

    /**
     * Read YYYY_ProjectName_Department_AzureID, when the name is in that shape.
     *
     * @return array<string,string>
     */
    public function fromName(string $name): array
    {
        if (!$this->naming->matches($name)) return [];

        [$year, $project, , $azureId] = explode('_', trim($name));

        return ['year' => $year, 'project' => $project, 'azure_id' => $azureId];
    }

    /**
     * Fill in what an asset was not told.
     *
     * Only blanks are filled. Someone who typed a year meant that year, and
     * an inheritance that overwrites a deliberate answer is worse than no
     * inheritance at all. Returns the keys that were actually applied, so the
     * audit entry can say what the folder contributed.
     *
     * @return array<string,string>
     */
    public function applyTo(MediaFile $media, ?MediaFolder $folder = null): array
    {
        $folder ??= $media->folder_id ? MediaFolder::find($media->folder_id) : null;
        $context = $this->forFolder($folder);
        if ($context === []) return [];

        $applied = [];
        $custom = $media->custom_metadata ?? [];

        if (blank($media->year) && isset($context['year']) && ctype_digit($context['year'])) {
            $media->year = (int) $context['year'];
            $applied['year'] = $context['year'];
        }

        // Project, Azure ID, stage and scene are administrator-defined fields,
        // so they live where the other administrator-defined fields live.
        foreach (['project', 'azure_id', 'stage', 'scene'] as $key) {
            if (!isset($context[$key])) continue;
            if (blank($custom[$key] ?? null)) {
                $custom[$key] = $context[$key];
                $applied[$key] = $context[$key];
            }
        }

        if ($applied !== []) {
            $media->custom_metadata = $custom;
            $media->save();
        }

        return $applied;
    }

    /** The context a screen should show for a folder, ready to display. */
    public function describe(?MediaFolder $folder): array
    {
        $context = $this->forFolder($folder);

        return [
            'role' => $folder?->folder_role,
            'context' => $context,
            'inherited' => $folder ? array_diff_key($context, $this->contextOf($folder)) : [],
        ];
    }
}
