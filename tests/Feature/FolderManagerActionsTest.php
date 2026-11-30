<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Department;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What a user reported on 28 November 2026, after the folder workspace had
 * been in real use for a week:
 *
 *   "folder delete karti vakhate ane rename karti vakhate err ave che"
 *   "file move karva mate UI based feture nathi, je rit che e long time chale"
 *   "folder move nu option nathi"
 *   "folder view mathi files ne direct preview nathi kari shakati"
 *   "folder view ma option bahu ocha che, download, copy, past, etc"
 *   "imported files ne portal ma rename nathi kari shakati"
 *
 * The first one was the worst, and it was not what it looked like. Rename and
 * delete both worked; both then answered with back(), a 302. The workspace
 * calls them with fetch, and fetch follows a redirect with the SAME method, so
 * PATCH and DELETE landed on a route that takes neither - 405 - and the screen
 * reported a failure for work that had already been done. Afterwards the
 * screen was still standing in a folder that no longer existed, so every later
 * read came back "No query results for model [MediaFolder] N".
 */
class FolderManagerActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::put('metadata.settings', ['required_fields' => []]);
        Storage::fake('media');
    }

    private function department(string $name = 'Audio Video'): Department
    {
        return Department::firstOrCreate(['name' => $name], ['is_active' => true, 'is_system' => false]);
    }

    private function user(string $role = 'department-admin', ?Department $department = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'department_id' => ($department ?? $this->department())->id,
            'status' => 'active',
        ]);
    }

    private function folder(string $name, ?MediaFolder $parent = null, ?Department $department = null): MediaFolder
    {
        return MediaFolder::create([
            'department_id' => ($department ?? $this->department())->id,
            'parent_id' => $parent?->id,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    private function file(string $name, ?MediaFolder $folder = null, ?Department $department = null): MediaFile
    {
        $path = 'uploads/images/'.\Illuminate\Support\Str::uuid().'.png';
        Storage::disk('media')->put($path, 'these-are-the-bytes');

        return MediaFile::create([
            'name' => $name, 'type' => 'image', 'size' => 19,
            'department_id' => ($department ?? $this->department())->id,
            'folder_id' => $folder?->id,
            'category_id' => Category::firstOrCreate(['name' => 'Events'])->id,
            'file_path' => $path,
            'access_policy' => 'public',
            'uploaded_by' => $this->user('super-admin')->id,
        ]);
    }

    // ------------------------------------------------- the reported failure

    public function test_renaming_a_folder_answers_json_and_not_a_redirect(): void
    {
        $folder = $this->folder('Before');

        $response = $this->actingAs($this->user())
            ->patchJson('/folders/'.$folder->id, ['name' => 'After']);

        $response->assertOk()->assertJsonPath('folder.name', 'After');
        $this->assertSame('After', $folder->fresh()->name);
    }

    public function test_deleting_a_folder_answers_json_and_names_the_parent(): void
    {
        $parent = $this->folder('Parent');
        $child = $this->folder('Child', $parent);

        $response = $this->actingAs($this->user())->deleteJson('/folders/'.$child->id);

        $response->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('parent_id', $parent->id);
        $this->assertNull(MediaFolder::find($child->id));
    }

    /** A folder created from the workspace answers with the folder, not a page. */
    public function test_creating_a_folder_answers_json(): void
    {
        $response = $this->actingAs($this->user())
            ->postJson('/folders', ['name' => 'Fresh', 'department_id' => $this->department()->id]);

        $response->assertOk()->assertJsonPath('folder.name', 'Fresh');
    }

    /**
     * The second half of the same report: after the delete, the screen was
     * still asking for the folder it had been standing in.
     */
    public function test_reading_a_folder_that_has_gone_shows_the_root_instead_of_failing(): void
    {
        $folder = $this->folder('Gone');
        $id = $folder->id;
        $folder->delete();

        $response = $this->actingAs($this->user())->getJson('/folders?folder_id='.$id);

        $response->assertOk();
        $this->assertNotNull($response->json('vanished'), 'The screen should be told why it is seeing the root.');
        $this->assertNull($response->json('current'));
    }

    /** And the Recycle Bin move the workspace calls has the same shape. */
    public function test_moving_files_to_the_recycle_bin_answers_json(): void
    {
        $file = $this->file('doomed.png');

        $this->actingAs($this->user())
            ->deleteJson('/files/bulk-delete', ['ids' => [$file->id]])
            ->assertOk()
            ->assertJsonPath('deleted', 1);

        $this->assertSoftDeleted('media_files', ['id' => $file->id]);
    }

    // ------------------------------------------------------- moving a folder

    public function test_a_folder_can_be_moved_under_another(): void
    {
        $a = $this->folder('A');
        $b = $this->folder('B');

        $this->actingAs($this->user())
            ->patchJson('/folders/'.$b->id, ['parent_id' => $a->id])
            ->assertOk();

        $this->assertSame($a->id, $b->fresh()->parent_id);
    }

    public function test_a_folder_cannot_be_moved_inside_itself(): void
    {
        $parent = $this->folder('Parent');
        $child = $this->folder('Child', $parent);

        $this->actingAs($this->user())
            ->patchJson('/folders/'.$parent->id, ['parent_id' => $child->id])
            ->assertStatus(422);

        $this->assertNull($parent->fresh()->parent_id);
    }

    // ---------------------------------------------------- renaming an asset

    public function test_an_asset_can_be_renamed_and_keeps_its_extension(): void
    {
        $file = $this->file('DSC_0481.png');

        $this->actingAs($this->user())
            ->patchJson('/files/'.$file->id.'/rename', ['name' => 'Annakut evening aarti'])
            ->assertOk();

        $this->assertSame('Annakut evening aarti.png', $file->fresh()->name);
    }

    /** Typing the extension back does not double it. */
    public function test_renaming_does_not_repeat_the_extension(): void
    {
        $file = $this->file('one.png');

        $this->actingAs($this->user())
            ->patchJson('/files/'.$file->id.'/rename', ['name' => 'two.png'])
            ->assertOk();

        $this->assertSame('two.png', $file->fresh()->name);
    }

    /** A name that is only an extension, or only slashes, is not a name. */
    public function test_a_blank_rename_is_refused(): void
    {
        $file = $this->file('keep.png');

        $this->actingAs($this->user())
            ->patchJson('/files/'.$file->id.'/rename', ['name' => '.png'])
            ->assertStatus(422);

        $this->assertSame('keep.png', $file->fresh()->name);
    }

    public function test_a_viewer_cannot_rename_an_asset(): void
    {
        $file = $this->file('safe.png');

        $this->actingAs($this->user('viewer'))
            ->patchJson('/files/'.$file->id.'/rename', ['name' => 'theirs'])
            ->assertStatus(403);

        $this->assertSame('safe.png', $file->fresh()->name);
    }

    // ------------------------------------------------------ copying an asset

    /**
     * A copy is a second asset. If it shared the original's bytes, replacing
     * either one would quietly destroy the other's current version.
     */
    public function test_a_copy_is_a_separate_asset_with_bytes_of_its_own(): void
    {
        $source = $this->folder('Source');
        $target = $this->folder('Target');
        $file = $this->file('original.png', $source);

        $response = $this->actingAs($this->user())
            ->postJson('/folders/copy-files', ['media_ids' => [$file->id], 'folder_id' => $target->id]);

        $response->assertOk();
        $copyId = $response->json('files.0.id');
        $copy = MediaFile::findOrFail($copyId);

        $this->assertNotSame($file->id, $copy->id);
        $this->assertSame($target->id, $copy->folder_id);
        $this->assertNotSame($file->file_path, $copy->file_path, 'A copy must have its own bytes.');
        $this->assertTrue(Storage::disk('media')->exists($copy->file_path));
        $this->assertSame(1, (int) $copy->current_version);
        // The original is untouched, in its own folder, with its own name.
        $this->assertSame($source->id, $file->fresh()->folder_id);
        $this->assertSame('original.png', $file->fresh()->name);
    }

    public function test_a_copy_cannot_cross_into_another_department(): void
    {
        $other = $this->department('Website');
        $elsewhere = $this->folder('Theirs', null, $other);
        $file = $this->file('ours.png');

        // Refused before the department comparison is even reached: a folder
        // in another department is not this person's to write into at all.
        $this->actingAs($this->user())
            ->postJson('/folders/copy-files', ['media_ids' => [$file->id], 'folder_id' => $elsewhere->id])
            ->assertStatus(403);

        $this->assertSame(1, MediaFile::where('name', 'like', '%ours%')->count());
    }

    public function test_a_viewer_cannot_copy(): void
    {
        $file = $this->file('nope.png');

        $this->actingAs($this->user('viewer'))
            ->postJson('/folders/copy-files', ['media_ids' => [$file->id]])
            ->assertStatus(403);
    }

    // ------------------------------------------------------- opening an asset

    /**
     * Double-clicking a file in the folder view did nothing at all. It now
     * asks for the asset and opens the preview Browse already uses, so the
     * portal has one preview and not two.
     */
    public function test_one_asset_can_be_read_for_the_preview(): void
    {
        $file = $this->file('shown.png');

        $this->actingAs($this->user())
            ->getJson('/files/'.$file->id)
            ->assertOk()
            ->assertJsonPath('file.id', $file->id)
            ->assertJsonPath('file.name', 'shown.png')
            ->assertJsonStructure(['file' => ['can_download', 'access_policy', 'download_url']]);
    }

    /**
     * Reading one asset goes through the same visibility rule as the grid, so
     * a private asset belonging to another department stays out of reach. A
     * public or protected one is visible by design - that is what those
     * policies mean - so the private case is the one worth asserting.
     */
    public function test_a_private_asset_in_another_department_is_not_readable(): void
    {
        $other = $this->department('Website');
        $file = $this->file('theirs.png', null, $other);
        $file->forceFill(['access_policy' => 'private'])->save();

        $this->actingAs($this->user('department-operator'))
            ->getJson('/files/'.$file->id)
            ->assertStatus(403);
    }

    public function test_a_public_asset_in_another_department_is_still_readable(): void
    {
        $other = $this->department('Website');
        $file = $this->file('shared.png', null, $other);

        $this->actingAs($this->user('department-operator'))
            ->getJson('/files/'.$file->id)
            ->assertOk()
            ->assertJsonPath('file.name', 'shared.png');
    }
}
