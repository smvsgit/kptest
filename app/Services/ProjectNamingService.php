<?php

namespace App\Services;

use App\Models\SystemSetting;

/**
 * The naming convention for a new project root folder.
 *
 * The 7 December addendum sets the pattern for new roots:
 *
 *     YYYY_ProjectName_Department_AzureID
 *
 * and leaves asset filenames on their own convention,
 * YYYY_AzureTicketNumber_AssetName_V#, which MediaVersionService keeps.
 *
 * Two things the addendum is explicit about, and both are honoured here:
 * it applies to **new** roots, and historical records are not renamed. So
 * nothing in the portal rewrites an existing folder, and a name that does not
 * match is reported rather than refused unless an administrator has chosen to
 * require it.
 *
 * Only top-level folders are project roots. A folder inside a project is part
 * of the project and has nothing to do with this.
 */
class ProjectNamingService
{
    public const SETTING = 'folders.project_naming';

    public const DEFAULTS = [
        // 'off' says nothing, 'advise' reports a mismatch, 'require' refuses it.
        'mode' => 'advise',
        'pattern' => 'YYYY_ProjectName_Department_AzureID',
        'year_min' => 2000,
    ];

    public function settings(): array
    {
        return array_replace(self::DEFAULTS, SystemSetting::valueFor(self::SETTING, []) ?: []);
    }

    public function mode(): string
    {
        $mode = (string) ($this->settings()['mode'] ?? 'advise');

        return in_array($mode, ['off', 'advise', 'require'], true) ? $mode : 'advise';
    }

    /**
     * Does this name follow the convention?
     *
     * Four parts separated by underscores: a plausible year, a project name,
     * a department and an Azure ID. The middle two are deliberately loose -
     * the portal is checking the shape, not policing vocabulary - but neither
     * may be empty and neither may contain a separator.
     */
    public function matches(string $name): bool
    {
        $parts = explode('_', trim($name));
        if (count($parts) !== 4) return false;

        [$year, $project, $department, $azureId] = $parts;

        $yearMin = (int) ($this->settings()['year_min'] ?? 2000);
        if (!preg_match('/^\d{4}$/', $year) || (int) $year < $yearMin || (int) $year > (int) date('Y') + 5) {
            return false;
        }

        foreach ([$project, $department, $azureId] as $part) {
            if (trim($part) === '') return false;
        }

        return true;
    }

    /** What to say when it does not match. Null when there is nothing to say. */
    public function adviceFor(string $name, bool $isProjectRoot): ?string
    {
        if (!$isProjectRoot || $this->mode() === 'off' || $this->matches($name)) return null;

        return __('messages.folder.naming_advice', ['pattern' => (string) $this->settings()['pattern']]);
    }

    /** Build a conforming name from its parts, for a template or a generator. */
    public function build(int $year, string $project, string $department, string $azureId): string
    {
        $clean = fn (string $value) => preg_replace('/[^A-Za-z0-9-]/', '', str_replace(' ', '', trim($value))) ?: 'Unnamed';

        return $year.'_'.$clean($project).'_'.$clean($department).'_'.$clean($azureId);
    }
}
