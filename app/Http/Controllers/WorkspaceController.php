<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditService;
use App\Services\WorkspaceService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Workspaces: setting one up, and saying what it decides for itself (F25).
 *
 * A workspace owns departments. Everything else - which assets, which users,
 * which rules - follows from that, so creating a second workspace is a matter
 * of naming it, moving departments into it, and answering the questions it is
 * allowed to answer differently.
 */
class WorkspaceController extends Controller
{
    public function __construct(private WorkspaceService $workspaces) {}

    public function index(Request $request)
    {
        $this->assertAdmin($request);

        return response()->json([
            'workspaces' => Workspace::query()->with('owner:id,name')->orderBy('name')->get()
                ->map(fn (Workspace $workspace) => $this->payload($workspace))->all(),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name', 'workspace_id']),
            'setting_keys' => Workspace::SETTING_KEYS,
            'memberships' => WorkspaceMember::MEMBERSHIPS,
        ]);
    }

    public function store(Request $request, AuditService $audit)
    {
        $this->assertAdmin($request);
        $data = $this->validated($request);

        $workspace = Workspace::create($data + ['slug' => $this->slugFor($data['name'])]);
        $audit->log($request, 'workspace.created', $workspace, 'Workspace created.', ['name' => $workspace->name]);

        return response()->json(['workspace' => $this->payload($workspace), 'message' => __('messages.workspace.created')], 201);
    }

    public function update(Request $request, Workspace $workspace, AuditService $audit)
    {
        $this->assertAdmin($request);
        $workspace->update($this->validated($request));
        $audit->log($request, 'workspace.updated', $workspace, 'Workspace updated.', ['name' => $workspace->name]);

        return response()->json(['workspace' => $this->payload($workspace->fresh()), 'message' => __('messages.workspace.updated')]);
    }

    public function destroy(Request $request, Workspace $workspace, AuditService $audit)
    {
        $this->assertAdmin($request);
        abort_if($workspace->is_default, 422, __('messages.workspace.default_stays'));
        // Deleting a workspace must not quietly orphan what it held.
        abort_if($workspace->departments()->exists(), 422, __('messages.workspace.has_departments'));

        $audit->log($request, 'workspace.deleted', $workspace, 'Workspace deleted.', ['name' => $workspace->name]);
        $workspace->delete();

        return response()->json(['deleted' => true, 'message' => __('messages.workspace.deleted')]);
    }

    /** Move a department into a workspace. */
    public function assignDepartment(Request $request, Workspace $workspace, AuditService $audit)
    {
        $this->assertAdmin($request);
        $data = $request->validate(['department_id' => 'required|integer|exists:departments,id']);

        $department = Department::findOrFail($data['department_id']);
        $department->forceFill(['workspace_id' => $workspace->id])->save();

        $audit->log($request, 'workspace.department.assigned', $workspace, 'Department moved into workspace.', [
            'department_id' => (int) $department->id, 'department' => $department->name,
        ]);

        return response()->json(['message' => __('messages.workspace.department_assigned')]);
    }

    public function addMember(Request $request, Workspace $workspace, AuditService $audit)
    {
        $this->assertAdmin($request);
        $data = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'membership' => ['required', Rule::in(WorkspaceMember::MEMBERSHIPS)],
        ]);

        $user = User::findOrFail($data['user_id']);
        $this->workspaces->addMember($workspace, $user, $data['membership'], $request->user());

        $audit->log($request, 'workspace.member.added', $workspace, 'Workspace membership set.', [
            'user_id' => (int) $user->id, 'membership' => $data['membership'],
        ]);

        return response()->json(['message' => __('messages.workspace.member_added')]);
    }

    public function removeMember(Request $request, Workspace $workspace, User $user, AuditService $audit)
    {
        $this->assertAdmin($request);
        WorkspaceMember::where('workspace_id', $workspace->id)->where('user_id', $user->id)->delete();

        $audit->log($request, 'workspace.member.removed', $workspace, 'Workspace membership removed.', ['user_id' => (int) $user->id]);

        return response()->json(['message' => __('messages.workspace.member_removed')]);
    }

    // --------------------------------------------------------------- bits

    private function assertAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'super-admin', 403);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'is_active' => 'sometimes|boolean',
            'owner_user_id' => 'nullable|integer|exists:users,id',
            'settings' => 'nullable|array',
        ]);

        // Only the keys a workspace is allowed to answer for itself. Anything
        // else is dropped rather than stored and silently ignored later.
        $settings = [];
        foreach ((array) ($data['settings'] ?? []) as $key => $value) {
            if (in_array($key, Workspace::SETTING_KEYS, true)) $settings[$key] = $value;
        }
        $data['settings'] = $settings;

        return $data;
    }

    private function slugFor(string $name): string
    {
        $base = Str::slug($name) ?: 'workspace';
        $slug = $base;
        for ($n = 2; Workspace::where('slug', $slug)->exists(); $n++) $slug = $base.'-'.$n;

        return $slug;
    }

    private function payload(Workspace $workspace): array
    {
        return [
            'id' => (int) $workspace->id,
            'name' => $workspace->name,
            'slug' => $workspace->slug,
            'description' => $workspace->description,
            'is_active' => (bool) $workspace->is_active,
            'is_default' => (bool) $workspace->is_default,
            'owner' => $workspace->owner?->name,
            'owner_user_id' => $workspace->owner_user_id ? (int) $workspace->owner_user_id : null,
            'settings' => $workspace->ownSettings(),
            'department_ids' => $workspace->departments()->pluck('id')->map('intval')->all(),
            'members' => WorkspaceMember::where('workspace_id', $workspace->id)
                ->with('user:id,name,email,role')->get()
                ->map(fn (WorkspaceMember $member) => [
                    'user_id' => (int) $member->user_id,
                    'name' => $member->user?->name,
                    'email' => $member->user?->email,
                    'membership' => $member->membership,
                ])->values()->all(),
        ];
    }
}
