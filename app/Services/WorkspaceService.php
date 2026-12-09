<?php

namespace App\Services;

use App\Models\Department;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;

/**
 * Which workspace something is in, and what that workspace has decided (F25).
 *
 * The 8 December review asked for two workspaces with independent schemas,
 * dictionaries, AI settings, retention, connectors and memberships. The hard
 * part of that is not storing the settings; it is making sure there is one
 * answer to "which rule applies here" rather than two that can disagree.
 *
 * So: a workspace owns departments, and everything else reaches its workspace
 * through a department. An asset's workspace is its department's. A person's
 * is their department's. There is no second hierarchy to drift.
 *
 * Every workspace setting falls back to the system-wide answer when the
 * workspace has not set it, which is what makes an upgrade invisible: one
 * workspace that sets nothing behaves exactly as the portal did before.
 */
class WorkspaceService
{
    /** @var array<string,mixed> resolved once per request */
    private array $cache = [];

    public function default(): ?Workspace
    {
        return $this->cache['default'] ??= Workspace::query()->where('is_default', true)->first()
            ?: Workspace::query()->orderBy('id')->first();
    }

    public function forDepartment(?int $departmentId): ?Workspace
    {
        if (!$departmentId) return $this->default();

        $key = 'dept:'.$departmentId;
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];

        $workspaceId = Department::whereKey($departmentId)->value('workspace_id');

        return $this->cache[$key] = $workspaceId
            ? Workspace::find($workspaceId)
            : $this->default();
    }

    public function forUser(?User $user): ?Workspace
    {
        return $this->forDepartment($user?->department_id);
    }

    /**
     * The rules in force for a department, workspace answer first.
     *
     * @return array<string,mixed>
     */
    public function settingsForDepartment(?int $departmentId): array
    {
        return $this->forDepartment($departmentId)?->ownSettings() ?? [];
    }

    /**
     * One setting, with the system-wide value behind it.
     *
     * $systemDefault is what the portal would have answered before workspaces
     * existed, so passing the existing lookup keeps behaviour identical for an
     * installation that has made no workspace decisions.
     */
    public function setting(?int $departmentId, string $key, mixed $systemDefault = null): mixed
    {
        $value = $this->settingsForDepartment($departmentId)[$key] ?? null;

        return $value === null || $value === '' ? $systemDefault : $value;
    }

    // ---------------------------------------------------------- membership

    /** Is this person a member of this workspace, and in what capacity? */
    public function membership(User $user, ?Workspace $workspace = null): ?string
    {
        $workspace ??= $this->forUser($user);
        if (!$workspace) return null;

        return WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->value('membership');
    }

    /**
     * An external member sees nothing by default.
     *
     * Two things make someone external, and either is enough: the portal role
     * says so, or their workspace membership does. The review asked for the
     * role semantics and for workspace membership, and an organisation will
     * reasonably use one or the other, so neither is allowed to be the only
     * way of saying it.
     */
    public function isExternal(User $user): bool
    {
        if ($user->role === 'external-member') return true;

        return $this->membership($user) === 'external';
    }

    public function addMember(Workspace $workspace, User $user, string $membership, ?User $by = null): WorkspaceMember
    {
        $membership = in_array($membership, WorkspaceMember::MEMBERSHIPS, true) ? $membership : 'member';

        return WorkspaceMember::updateOrCreate(
            ['workspace_id' => $workspace->id, 'user_id' => $user->id],
            ['membership' => $membership, 'added_by' => $by?->id],
        );
    }

    /** The workspaces a person may act in. Super Admin sees them all. */
    public function visibleTo(User $user)
    {
        if ($user->role === 'super-admin') return Workspace::query()->orderBy('name')->get();

        $own = $this->forUser($user);
        $ids = WorkspaceMember::where('user_id', $user->id)->pluck('workspace_id')->all();
        if ($own) $ids[] = $own->id;

        return Workspace::whereIn('id', array_unique($ids))->orderBy('name')->get();
    }

    // ------------------------------------------------------------- helpers

    /** Retention for one department's workspace, falling back to the system setting. */
    public function retentionDays(?int $departmentId): int
    {
        $system = (int) (SystemSetting::valueFor('recycle.retention', RecycleRetentionService::defaults())['retention_days']
            ?? RecycleRetentionService::DEFAULT_DAYS);

        return (int) $this->setting($departmentId, 'retention_days', $system);
    }

    /** The metadata fields a workspace requires, or the system list. */
    public function requiredFields(?int $departmentId, array $systemFields): array
    {
        $fields = $this->setting($departmentId, 'required_fields', null);

        return is_array($fields) ? array_values($fields) : $systemFields;
    }

    /** May this workspace use this integration connection? */
    public function allowsConnector(?int $departmentId, int $connectionId): bool
    {
        $allowed = $this->setting($departmentId, 'connector_ids', null);
        // No list means no restriction. An empty list is a decision to allow
        // nothing, and is respected as one.
        if (!is_array($allowed)) return true;

        return in_array($connectionId, array_map('intval', $allowed), true);
    }
}
