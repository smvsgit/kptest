<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\FolderTemplate;
use App\Models\MediaFolder;
use App\Services\AuditService;
use App\Services\FolderTemplateService;
use App\Services\ProjectNamingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The folder-template generator (F28).
 *
 * Administrators maintain the templates; anyone who may create folders may
 * run one. Creating fifteen folders is still creating folders, so the rules
 * are the folder rules - a template does not become a way around them.
 */
class FolderTemplateController extends Controller
{
    public function __construct(private FolderTemplateService $templates) {}

    /** Every template an administrator maintains. */
    public function index(Request $request)
    {
        $this->assertAdmin($request);

        return response()->json([
            'templates' => FolderTemplate::query()->orderBy('name')->get()->map(fn (FolderTemplate $t) => $this->payload($t))->all(),
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'roles' => FolderTemplateService::ROLES,
            'repeats' => FolderTemplateService::REPEATS,
            'naming_pattern' => app(ProjectNamingService::class)->settings()['pattern'] ?? null,
        ]);
    }

    /** The templates this user may run, for the folder screen. */
    public function available(Request $request)
    {
        return response()->json([
            'templates' => $this->templates->availableFor($request->user())
                ->map(fn (FolderTemplate $t) => ['id' => (int) $t->id, 'name' => $t->name, 'description' => $t->description])
                ->values()->all(),
        ]);
    }

    public function store(Request $request, AuditService $audit)
    {
        $this->assertAdmin($request);
        $data = $this->validated($request);

        $template = FolderTemplate::create($data + ['created_by' => $request->user()->id]);
        $audit->log($request, 'folder_template.created', $template, 'Folder template created.', ['name' => $template->name]);

        return response()->json(['template' => $this->payload($template), 'message' => __('messages.template.created')], 201);
    }

    public function update(Request $request, FolderTemplate $folderTemplate, AuditService $audit)
    {
        $this->assertAdmin($request);
        $folderTemplate->update($this->validated($request));
        $audit->log($request, 'folder_template.updated', $folderTemplate, 'Folder template updated.', ['name' => $folderTemplate->name]);

        return response()->json(['template' => $this->payload($folderTemplate->fresh()), 'message' => __('messages.template.updated')]);
    }

    public function destroy(Request $request, FolderTemplate $folderTemplate, AuditService $audit)
    {
        $this->assertAdmin($request);
        // Folders already made from it keep working; template_id is only a
        // record of where they came from.
        $audit->log($request, 'folder_template.deleted', $folderTemplate, 'Folder template deleted.', ['name' => $folderTemplate->name]);
        $folderTemplate->delete();

        return response()->json(['deleted' => true, 'message' => __('messages.template.deleted')]);
    }

    /**
     * What this template would create, without creating it.
     *
     * The screen calls this on every keystroke in the variables, so an
     * administrator testing a template with two scene groups sees the whole
     * tree before anything exists.
     */
    public function preview(Request $request, FolderTemplate $folderTemplate)
    {
        $variables = $this->templates->variables((array) $request->input('variables', []));
        $tree = $this->templates->render((array) $folderTemplate->structure, $variables);

        return response()->json([
            'tree' => $tree,
            'count' => $this->countTree($tree),
            'variables' => $variables,
        ]);
    }

    /** Run a template and create the folders. */
    public function apply(Request $request, FolderTemplate $folderTemplate, AuditService $audit)
    {
        abort_unless(in_array($request->user()->role, ['super-admin', 'department-admin'], true), 403);
        abort_unless($folderTemplate->is_active, 422, __('messages.template.inactive'));

        $data = $request->validate([
            'parent_id' => 'nullable|integer|exists:media_folders,id',
            'department_id' => 'nullable|integer|exists:departments,id',
            'variables' => 'nullable|array',
        ]);

        $parent = !empty($data['parent_id']) ? MediaFolder::find((int) $data['parent_id']) : null;
        $departmentId = $parent?->department_id
            ?? ($request->user()->role === 'super-admin' ? ($data['department_id'] ?? $request->user()->department_id) : $request->user()->department_id);
        abort_unless($departmentId, 422, __('messages.template.no_department'));

        if ($request->user()->role !== 'super-admin') {
            abort_unless((int) $departmentId === (int) $request->user()->department_id, 403);
        }
        if ($folderTemplate->department_id && (int) $folderTemplate->department_id !== (int) $departmentId) {
            abort(422, __('messages.template.wrong_department'));
        }

        $variables = $this->templates->variables((array) ($data['variables'] ?? []));
        $tree = $this->templates->render((array) $folderTemplate->structure, $variables);
        abort_if($tree === [], 422, __('messages.template.empty'));

        // A template that builds a project root is still bound by the naming
        // convention; it is the thing that makes the convention easy to keep.
        $naming = app(ProjectNamingService::class);
        if ($parent === null && $naming->mode() === 'require') {
            foreach ($tree as $node) {
                if (!$naming->matches((string) $node['name'])) {
                    abort(422, (string) $naming->adviceFor((string) $node['name'], true));
                }
            }
        }

        $result = DB::transaction(fn () => $this->templates->create(
            $tree, (int) $departmentId, $request->user(), $parent?->id, (int) $folderTemplate->id
        ));

        $audit->log($request, 'folder_template.applied', $folderTemplate, 'Folder template applied.', [
            'created' => $result['created'], 'parent_id' => $parent?->id, 'department_id' => (int) $departmentId,
            'variables' => array_intersect_key($variables, array_flip(['year', 'project', 'department', 'azure_id'])),
        ]);

        return response()->json([
            'created' => $result['created'],
            'roots' => $result['roots'],
            'message' => __('messages.template.applied', ['count' => $result['created']]),
        ], 201);
    }

    /**
     * Duplicate an existing folder tree: master duplication (F28).
     *
     * Folders travel, assets stay. See FolderTemplateService::duplicate.
     */
    public function duplicateFolder(Request $request, MediaFolder $folder, AuditService $audit)
    {
        abort_unless(in_array($request->user()->role, ['super-admin', 'department-admin'], true), 403);
        abort_unless($request->user()->role === 'super-admin' || $folder->department_id === $request->user()->department_id, 403);

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'parent_id' => 'nullable|integer|exists:media_folders,id',
            'context' => 'nullable|array',
        ]);

        $parent = !empty($data['parent_id']) ? MediaFolder::find((int) $data['parent_id']) : null;
        if ($parent) {
            abort_unless((int) $parent->department_id === (int) $folder->department_id, 422, __('messages.folder.parent_mismatch'));
            // Copying a tree into itself would never finish.
            for ($node = $parent; $node; $node = $node->parent) {
                abort_if((int) $node->id === (int) $folder->id, 422, __('messages.template.into_itself'));
            }
        }

        $naming = app(ProjectNamingService::class);
        $advice = $naming->adviceFor($data['name'], $parent === null);
        if ($advice && $naming->mode() === 'require') abort(422, $advice);

        $context = [];
        foreach ((array) ($data['context'] ?? []) as $key => $value) {
            $key = strtolower((string) $key);
            if (in_array($key, \App\Services\FolderContextService::KEYS, true) && (string) $value !== '') {
                $context[$key] = (string) $value;
            }
        }

        $count = $this->templates->countSubtree($folder);
        $copy = DB::transaction(fn () => $this->templates->duplicate($folder, $data['name'], $parent?->id, $request->user(), $context));

        $audit->log($request, 'folder.duplicated', $copy, 'Folder tree duplicated.', [
            'source_id' => (int) $folder->id, 'folders' => $count,
        ]);

        return response()->json([
            'folder' => ['id' => (int) $copy->id, 'name' => $copy->name, 'parent_id' => $copy->parent_id],
            'folders' => $count,
            'message' => __('messages.template.duplicated', ['count' => $count]),
        ] + array_filter(['naming_advice' => $advice]), 201);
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
            'department_id' => 'nullable|integer|exists:departments,id',
            'is_active' => 'sometimes|boolean',
            'structure' => 'required|array',
        ]);

        $data['structure'] = $this->templates->validateStructure($data['structure']);

        return $data;
    }

    private function payload(FolderTemplate $template): array
    {
        return [
            'id' => (int) $template->id,
            'name' => $template->name,
            'description' => $template->description,
            'department_id' => $template->department_id ? (int) $template->department_id : null,
            'is_active' => (bool) $template->is_active,
            'structure' => $template->structure ?: [],
            'node_count' => $this->templates->countNodes((array) $template->structure),
        ];
    }

    private function countTree(array $tree): int
    {
        $count = 0;
        foreach ($tree as $node) $count += 1 + $this->countTree((array) ($node['children'] ?? []));

        return $count;
    }
}
