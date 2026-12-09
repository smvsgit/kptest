<?php

namespace App\Services;

use App\Models\FolderTemplate;
use App\Models\MediaFolder;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Folder templates: how a project tree gets built without anyone typing it.
 *
 * The 8 December review (F28) asked for an administrator-maintained generator
 * with variables and repeatable Scene groups, and for recursive duplication of
 * a master tree. Creating the same eleven folders by hand for every project is
 * not the same thing, and it is also where the naming convention quietly goes
 * wrong - one person writes "Scene 1", the next writes "scene-01".
 *
 * A template is a tree of nodes. A node is:
 *
 *     {
 *       "name": "Scene_{scene_number}_{scene}",   // variables allowed
 *       "role": "scene",                          // project | stage | scene | null
 *       "repeat": "scenes",                       // scenes | stages | null
 *       "context": {"scene": "{scene}"},          // optional, overrides the default
 *       "children": [ ... ]
 *     }
 *
 * A node with "repeat" is created once for every entry in that variable list,
 * so one node in the template becomes the whole Scene group. The role is what
 * FolderContextService later reads to answer "which project is this asset in",
 * which is why the generator and the inheritance are one feature, not two.
 *
 * Nothing here renames or touches an existing folder. The 7 December addendum
 * applies to new roots, and a template only ever creates.
 */
class FolderTemplateService
{
    public const ROLES = ['project', 'stage', 'scene'];

    public const REPEATS = ['scenes', 'stages'];

    /** Guard rails, so a template cannot ask for ten thousand folders. */
    public const MAX_DEPTH = 6;

    public const MAX_NODES = 300;

    public const MAX_REPEAT = 60;

    /**
     * Check a structure before it is stored.
     *
     * Returns the cleaned structure. Throws with field-keyed messages so the
     * Settings screen can show them next to the editor rather than as a 500.
     *
     * @param  array<int,mixed>  $nodes
     * @return array<int,array<string,mixed>>
     */
    public function validateStructure(array $nodes, int $depth = 1): array
    {
        if ($depth === 1 && $nodes === []) {
            throw ValidationException::withMessages(['structure' => __('messages.template.empty')]);
        }
        if ($depth > self::MAX_DEPTH) {
            throw ValidationException::withMessages(['structure' => __('messages.template.too_deep', ['max' => self::MAX_DEPTH])]);
        }

        $clean = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                throw ValidationException::withMessages(['structure' => __('messages.template.node_invalid')]);
            }

            $name = trim((string) ($node['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::withMessages(['structure' => __('messages.template.node_name')]);
            }
            // A template builds a tree, so a node name is one folder, never a path.
            if (str_contains($name, '/') || str_contains($name, chr(92))) {
                throw ValidationException::withMessages(['structure' => __('messages.template.node_separator')]);
            }

            $role = $node['role'] ?? null;
            if ($role !== null && !in_array($role, self::ROLES, true)) {
                throw ValidationException::withMessages(['structure' => __('messages.template.node_role')]);
            }

            $repeat = $node['repeat'] ?? null;
            if ($repeat !== null && !in_array($repeat, self::REPEATS, true)) {
                throw ValidationException::withMessages(['structure' => __('messages.template.node_repeat')]);
            }

            $context = [];
            foreach ((array) ($node['context'] ?? []) as $key => $value) {
                $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string) $key)) ?: null;
                if ($key) $context[$key] = (string) $value;
            }

            $children = $this->validateStructure((array) ($node['children'] ?? []), $depth + 1);

            $clean[] = array_filter([
                'name' => $name,
                'role' => $role,
                'repeat' => $repeat,
                'context' => $context ?: null,
                'children' => $children ?: null,
            ], fn ($value) => $value !== null);
        }

        if ($depth === 1 && $this->countNodes($clean) > self::MAX_NODES) {
            throw ValidationException::withMessages(['structure' => __('messages.template.too_many', ['max' => self::MAX_NODES])]);
        }

        return $clean;
    }

    /** @param array<int,array<string,mixed>> $nodes */
    public function countNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            $count += 1 + $this->countNodes((array) ($node['children'] ?? []));
        }

        return $count;
    }

    /**
     * The variables a template may use, with the values for one run.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function variables(array $input): array
    {
        $scenes = $this->list($input['scenes'] ?? []);
        $stages = $this->list($input['stages'] ?? []);

        return [
            'year' => (string) ($input['year'] ?? date('Y')),
            'project' => trim((string) ($input['project'] ?? '')),
            'department' => trim((string) ($input['department'] ?? '')),
            'azure_id' => trim((string) ($input['azure_id'] ?? '')),
            'scenes' => $scenes,
            'stages' => $stages,
        ];
    }

    /** A repeat list: strings, trimmed, blanks dropped, capped. */
    private function list(mixed $value): array
    {
        if (is_string($value)) $value = preg_split('/[\r\n,]+/', $value) ?: [];
        $items = [];
        foreach ((array) $value as $item) {
            $item = trim((string) $item);
            if ($item !== '') $items[] = $item;
        }

        return array_slice($items, 0, self::MAX_REPEAT);
    }

    /**
     * Turn a template into the tree of folders it would create.
     *
     * Nothing is written. The Settings screen shows this as a preview, and
     * apply() walks the same result, so what an administrator sees before
     * pressing the button is exactly what gets made.
     *
     * @return array<int,array{name:string,role:?string,context:array<string,string>,children:array}>
     */
    public function render(array $nodes, array $variables): array
    {
        $out = [];

        foreach ($nodes as $node) {
            $repeat = $node['repeat'] ?? null;

            if ($repeat) {
                $items = (array) ($variables[$repeat] ?? []);
                $singular = $repeat === 'scenes' ? 'scene' : 'stage';
                foreach (array_values($items) as $index => $item) {
                    $scope = $variables + [
                        $singular => $item,
                        $singular.'_number' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                    ];
                    $out[] = $this->renderNode($node, $scope, $singular, $item);
                }
                continue;
            }

            $out[] = $this->renderNode($node, $variables, null, null);
        }

        return $out;
    }

    private function renderNode(array $node, array $variables, ?string $repeatKey, ?string $repeatValue): array
    {
        $name = $this->fill((string) $node['name'], $variables);
        $role = $node['role'] ?? null;

        $context = [];
        foreach ((array) ($node['context'] ?? []) as $key => $value) {
            $context[$key] = $this->fill((string) $value, $variables);
        }

        // Defaults, so a sensible template needs no context map at all.
        if ($context === []) {
            if ($role === 'project') {
                $context = array_filter([
                    'year' => $variables['year'] ?? null,
                    'project' => $variables['project'] ?? null,
                    'azure_id' => $variables['azure_id'] ?? null,
                ], fn ($value) => (string) $value !== '');
            } elseif ($role === 'stage') {
                $context = ['stage' => $repeatKey === 'stage' ? (string) $repeatValue : $name];
            } elseif ($role === 'scene') {
                $context = ['scene' => $repeatKey === 'scene' ? (string) $repeatValue : $name];
            }
        }

        return [
            'name' => $name,
            'role' => $role,
            'context' => $context,
            'children' => $this->render((array) ($node['children'] ?? []), $variables),
        ];
    }

    /** Replace {variable} with its value. An unknown variable is left alone. */
    private function fill(string $text, array $variables): string
    {
        return (string) preg_replace_callback('/\{([a-z0-9_]+)\}/i', function (array $match) use ($variables) {
            $key = strtolower($match[1]);
            $value = $variables[$key] ?? null;

            return is_scalar($value) && (string) $value !== '' ? (string) $value : $match[0];
        }, $text);
    }

    /**
     * Create the folders a rendered tree describes.
     *
     * @param  array<int,array<string,mixed>>  $tree  from render()
     * @return array{created:int,roots:array<int,int>}
     */
    public function create(array $tree, int $departmentId, User $user, ?int $parentId = null, ?int $templateId = null): array
    {
        $created = 0;
        $roots = [];

        foreach ($tree as $node) {
            $folder = MediaFolder::create([
                'department_id' => $departmentId,
                'parent_id' => $parentId,
                'name' => $node['name'],
                'folder_role' => $node['role'] ?? null,
                'context' => $node['context'] ?: null,
                'template_id' => $templateId,
                'created_by' => $user->id,
            ]);
            $created++;
            if ($parentId === null) $roots[] = (int) $folder->id;

            $below = $this->create((array) ($node['children'] ?? []), $departmentId, $user, (int) $folder->id, $templateId);
            $created += $below['created'];
        }

        return ['created' => $created, 'roots' => $roots];
    }

    /**
     * Duplicate a folder tree: the master-tree duplication F28 asked for.
     *
     * Folders, roles and context travel; assets do not. A master tree is the
     * shape of a project, and copying three thousand files because someone
     * wanted the shape would be a surprise nobody asked for. The new root is
     * renamed, and the copies keep whatever role and context they had so the
     * duplicate behaves like a project from the first upload.
     */
    public function duplicate(MediaFolder $source, string $newName, ?int $parentId, User $user, array $contextOverride = []): MediaFolder
    {
        $copy = MediaFolder::create([
            'department_id' => $source->department_id,
            'parent_id' => $parentId,
            'name' => $newName,
            'description' => $source->description,
            'folder_role' => $source->folder_role,
            'context' => $contextOverride ?: ($source->context ?: null),
            'template_id' => $source->template_id,
            'created_by' => $user->id,
        ]);

        $this->copyChildren($source, $copy, $user, 1);

        return $copy;
    }

    private function copyChildren(MediaFolder $source, MediaFolder $target, User $user, int $depth): void
    {
        if ($depth > self::MAX_DEPTH + 2) return;

        foreach ($source->children()->orderBy('id')->get() as $child) {
            $copy = MediaFolder::create([
                'department_id' => $target->department_id,
                'parent_id' => $target->id,
                'name' => $child->name,
                'description' => $child->description,
                'folder_role' => $child->folder_role,
                'context' => $child->context ?: null,
                'template_id' => $child->template_id,
                'created_by' => $user->id,
            ]);
            $this->copyChildren($child, $copy, $user, $depth + 1);
        }
    }

    /** How many folders a duplicate would make, so the screen can warn first. */
    public function countSubtree(MediaFolder $folder, int $depth = 1): int
    {
        if ($depth > self::MAX_DEPTH + 2) return 0;

        $count = 1;
        foreach ($folder->children()->get() as $child) $count += $this->countSubtree($child, $depth + 1);

        return $count;
    }

    /** The templates a user may choose from. */
    public function availableFor(User $user)
    {
        return FolderTemplate::query()
            ->where('is_active', true)
            ->when($user->role !== 'super-admin', fn ($query) => $query->where(function ($inner) use ($user) {
                $inner->whereNull('department_id')->orWhere('department_id', $user->department_id);
            }))
            ->orderBy('name')
            ->get();
    }
}
