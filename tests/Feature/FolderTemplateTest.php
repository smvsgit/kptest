<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\FolderTemplate;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\FolderContextService;
use App\Services\FolderTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Folder templates (F28) and project context inheritance (F29).
 *
 * The December review found projects being built folder by folder, and
 * uploads landing blank inside a tree that knew exactly what they were. These
 * are the two ends of the same gap, so they are tested together: a template
 * creates the tree, and the tree describes what arrives in it.
 */
class FolderTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $department = Department::create(['name' => 'Multimedia', 'is_active' => true]);

        return User::create([
            'name' => 'Admin', 'email' => 'admin@example.test', 'password' => bcrypt('secret'),
            'role' => 'super-admin', 'department_id' => $department->id, 'is_active' => true,
        ]);
    }

    private function template(array $structure, ?int $departmentId = null): FolderTemplate
    {
        return FolderTemplate::create([
            'name' => 'Film project', 'structure' => $structure,
            'department_id' => $departmentId, 'is_active' => true,
        ]);
    }

    /** The shape of a project, with two scene groups, rendered before anything is made. */
    public function test_a_template_renders_a_repeat_group_once_per_scene(): void
    {
        $service = app(FolderTemplateService::class);

        $tree = $service->render([
            [
                'name' => '{year}_{project}_{department}_{azure_id}',
                'role' => 'project',
                'children' => [
                    ['name' => 'Brief'],
                    ['name' => 'Scene_{scene_number}_{scene}', 'role' => 'scene', 'repeat' => 'scenes',
                        'children' => [['name' => 'Footage'], ['name' => 'Stills']]],
                ],
            ],
        ], $service->variables([
            'year' => 2026, 'project' => 'Satsang', 'department' => 'Multimedia', 'azure_id' => 'AZ-41',
            'scenes' => "Opening\nClosing",
        ]));

        $this->assertSame('2026_Satsang_Multimedia_AZ-41', $tree[0]['name']);

        $children = array_column($tree[0]['children'], 'name');
        $this->assertSame(['Brief', 'Scene_01_Opening', 'Scene_02_Closing'], $children);

        // Each scene group carries its own subtree, not a shared one.
        $this->assertSame(['Footage', 'Stills'], array_column($tree[0]['children'][1]['children'], 'name'));
        $this->assertSame('Closing', $tree[0]['children'][2]['context']['scene']);
    }

    public function test_an_unknown_variable_is_left_alone_rather_than_emptied(): void
    {
        $service = app(FolderTemplateService::class);
        $tree = $service->render([['name' => 'Take_{nonsense}']], $service->variables([]));

        $this->assertSame('Take_{nonsense}', $tree[0]['name']);
    }

    public function test_a_template_with_a_path_for_a_name_is_refused(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(FolderTemplateService::class)->validateStructure([['name' => 'Footage/Raw']]);
    }

    public function test_a_template_deeper_than_the_limit_is_refused(): void
    {
        $node = ['name' => 'Deep'];
        for ($i = 0; $i < FolderTemplateService::MAX_DEPTH + 1; $i++) $node = ['name' => 'Deep', 'children' => [$node]];

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(FolderTemplateService::class)->validateStructure([$node]);
    }

    public function test_applying_a_template_creates_the_folders_with_their_roles(): void
    {
        $admin = $this->admin();
        $template = $this->template([
            ['name' => '{year}_{project}_{department}_{azure_id}', 'role' => 'project', 'children' => [
                ['name' => 'Scene_{scene_number}', 'role' => 'scene', 'repeat' => 'scenes'],
            ]],
        ]);

        $response = $this->actingAs($admin)->postJson("/folders/templates/{$template->id}/apply", [
            'variables' => ['year' => 2026, 'project' => 'Satsang', 'department' => 'Multimedia', 'azure_id' => 'AZ-41', 'scenes' => ['A', 'B']],
        ]);

        $response->assertCreated();
        $this->assertSame(3, $response->json('created'));

        $root = MediaFolder::where('name', '2026_Satsang_Multimedia_AZ-41')->firstOrFail();
        $this->assertSame('project', $root->folder_role);
        $this->assertSame('2026', $root->context['year']);
        $this->assertSame(2, $root->children()->count());
        $this->assertSame('scene', $root->children()->first()->folder_role);
    }

    public function test_a_template_run_cannot_reach_into_another_department(): void
    {
        $admin = $this->admin();
        $other = Department::create(['name' => 'Accounts', 'is_active' => true]);
        $operator = User::create([
            'name' => 'Dept admin', 'email' => 'dept@example.test', 'password' => bcrypt('secret'),
            'role' => 'department-admin', 'department_id' => $admin->department_id, 'is_active' => true,
        ]);
        $template = $this->template([['name' => 'Anything']]);

        $this->actingAs($operator)
            ->postJson("/folders/templates/{$template->id}/apply", ['department_id' => $other->id])
            ->assertCreated(); // their own department is used; the request does not choose

        $this->assertSame(0, MediaFolder::where('department_id', $other->id)->count());
    }

    public function test_duplicating_a_tree_copies_folders_but_not_assets(): void
    {
        $admin = $this->admin();
        $root = MediaFolder::create(['department_id' => $admin->department_id, 'name' => 'Master', 'folder_role' => 'project', 'context' => ['project' => 'Master'], 'created_by' => $admin->id]);
        $child = MediaFolder::create(['department_id' => $admin->department_id, 'parent_id' => $root->id, 'name' => 'Footage', 'created_by' => $admin->id]);
        MediaFile::create([
            'name' => 'clip.mp4', 'type' => 'video', 'size' => 10, 'department_id' => $admin->department_id,
            'folder_id' => $child->id, 'file_path' => 'uploads/videos/clip.mp4', 'asset_status' => 'active',
            'access_policy' => 'protected', 'uploaded_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->postJson("/folders/{$root->id}/duplicate", ['name' => '2026_Copy_Multimedia_AZ-9']);
        $response->assertCreated();

        $copy = MediaFolder::findOrFail($response->json('folder.id'));
        $this->assertSame('project', $copy->folder_role);
        $this->assertSame(1, $copy->children()->count());
        $this->assertSame('Footage', $copy->children()->first()->name);
        // One clip, still only in the original.
        $this->assertSame(1, MediaFile::count());
        $this->assertSame($child->id, MediaFile::first()->folder_id);
    }

    public function test_a_folder_cannot_be_duplicated_into_itself(): void
    {
        $admin = $this->admin();
        $root = MediaFolder::create(['department_id' => $admin->department_id, 'name' => 'Master', 'created_by' => $admin->id]);
        $child = MediaFolder::create(['department_id' => $admin->department_id, 'parent_id' => $root->id, 'name' => 'Inside', 'created_by' => $admin->id]);

        $this->actingAs($admin)
            ->postJson("/folders/{$root->id}/duplicate", ['name' => 'Copy', 'parent_id' => $child->id])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------ context

    public function test_context_is_merged_down_the_tree_with_the_nearest_folder_winning(): void
    {
        $admin = $this->admin();
        $project = MediaFolder::create(['department_id' => $admin->department_id, 'name' => 'Project', 'folder_role' => 'project', 'context' => ['year' => '2026', 'project' => 'Satsang'], 'created_by' => $admin->id]);
        $stage = MediaFolder::create(['department_id' => $admin->department_id, 'parent_id' => $project->id, 'name' => 'Edit', 'folder_role' => 'stage', 'context' => ['stage' => 'Edit'], 'created_by' => $admin->id]);
        $scene = MediaFolder::create(['department_id' => $admin->department_id, 'parent_id' => $stage->id, 'name' => 'Opening', 'folder_role' => 'scene', 'context' => ['scene' => 'Opening', 'project' => 'Satsang Part 2'], 'created_by' => $admin->id]);

        $context = app(FolderContextService::class)->forFolder($scene);

        $this->assertSame('2026', $context['year']);
        $this->assertSame('Edit', $context['stage']);
        $this->assertSame('Opening', $context['scene']);
        // The scene overrode the project name it was given.
        $this->assertSame('Satsang Part 2', $context['project']);
    }

    public function test_an_old_root_is_read_from_its_name_when_it_stores_nothing(): void
    {
        $admin = $this->admin();
        $root = MediaFolder::create(['department_id' => $admin->department_id, 'name' => '2024_Diwali_Multimedia_AZ-7', 'created_by' => $admin->id]);
        $child = MediaFolder::create(['department_id' => $admin->department_id, 'parent_id' => $root->id, 'name' => 'Stills', 'created_by' => $admin->id]);

        $context = app(FolderContextService::class)->forFolder($child);

        $this->assertSame('2024', $context['year']);
        $this->assertSame('Diwali', $context['project']);
        $this->assertSame('AZ-7', $context['azure_id']);
    }

    public function test_an_asset_inherits_what_it_was_not_told_and_keeps_what_it_was(): void
    {
        $admin = $this->admin();
        $folder = MediaFolder::create([
            'department_id' => $admin->department_id, 'name' => 'Project', 'folder_role' => 'project',
            'context' => ['year' => '2026', 'project' => 'Satsang', 'azure_id' => 'AZ-41'], 'created_by' => $admin->id,
        ]);
        $media = MediaFile::create([
            'name' => 'clip.mp4', 'type' => 'video', 'size' => 10, 'department_id' => $admin->department_id,
            'folder_id' => $folder->id, 'file_path' => 'uploads/videos/clip.mp4', 'asset_status' => 'draft',
            'access_policy' => 'protected', 'uploaded_by' => $admin->id,
            'year' => 2019, // deliberately set, and not the folder's year
        ]);

        $applied = app(FolderContextService::class)->applyTo($media);

        $this->assertArrayNotHasKey('year', $applied);
        $this->assertSame(2019, $media->fresh()->year);
        $this->assertSame('Satsang', $media->fresh()->custom_metadata['project']);
        $this->assertSame('AZ-41', $media->fresh()->custom_metadata['azure_id']);
    }

    public function test_a_blank_year_is_filled_from_the_folder(): void
    {
        $admin = $this->admin();
        $folder = MediaFolder::create([
            'department_id' => $admin->department_id, 'name' => 'Project', 'folder_role' => 'project',
            'context' => ['year' => '2026'], 'created_by' => $admin->id,
        ]);
        $media = MediaFile::create([
            'name' => 'clip.mp4', 'type' => 'video', 'size' => 10, 'department_id' => $admin->department_id,
            'folder_id' => $folder->id, 'file_path' => 'uploads/videos/clip.mp4', 'asset_status' => 'draft',
            'access_policy' => 'protected', 'uploaded_by' => $admin->id,
        ]);

        app(FolderContextService::class)->applyTo($media);

        $this->assertSame(2026, $media->fresh()->year);
    }

    public function test_the_upload_gate_accepts_a_year_the_folder_supplies(): void
    {
        $admin = $this->admin();
        SystemSetting::put('metadata.settings', ['required_fields' => ['year']]);
        $folder = MediaFolder::create([
            'department_id' => $admin->department_id, 'name' => 'Project', 'folder_role' => 'project',
            'context' => ['year' => '2026'], 'created_by' => $admin->id,
        ]);

        $category = \App\Models\Category::create(['name' => 'Photographs']);

        // No year is sent. Before F29 this was refused; the folder answers now.
        $response = $this->actingAs($admin)->post('/files', [
            'file' => \Illuminate\Http\UploadedFile::fake()->image('photo.jpg'),
            'folder_id' => $folder->id,
            'category_id' => $category->id,
            'access_policy' => 'protected',
        ]);

        $response->assertCreated();
        $this->assertSame(2026, MediaFile::latest('id')->first()->year);
    }

    public function test_setting_a_folder_context_by_hand_is_recorded(): void
    {
        $admin = $this->admin();
        $folder = MediaFolder::create(['department_id' => $admin->department_id, 'name' => 'Old tree', 'created_by' => $admin->id]);

        $this->actingAs($admin)->patchJson("/folders/{$folder->id}/context", [
            'folder_role' => 'project',
            'context' => ['year' => '2025', 'project' => 'Shibir', 'nonsense' => 'ignored'],
        ])->assertOk();

        $folder->refresh();
        $this->assertSame('project', $folder->folder_role);
        $this->assertSame(['year' => '2025', 'project' => 'Shibir'], $folder->context);
    }

    public function test_only_a_super_admin_maintains_templates(): void
    {
        $admin = $this->admin();
        $operator = User::create([
            'name' => 'Operator', 'email' => 'op@example.test', 'password' => bcrypt('secret'),
            'role' => 'department-operator', 'department_id' => $admin->department_id, 'is_active' => true,
        ]);

        $this->actingAs($operator)->getJson('/settings/folder-templates')->assertForbidden();
        $this->actingAs($admin)->getJson('/settings/folder-templates')->assertOk();
    }
}
