<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MediaFile;
use App\Models\SystemSetting;
use App\Services\MediaTypeService;
use App\Services\UploadPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 3D and logical file-type support (review F31).
 *
 * A .blend was refused at preflight and Browse offered only image, video,
 * audio and document. Underneath that were two separate problems: the answer
 * to "what kind is this file" was copied into five places, and the database
 * column was an enumeration of exactly those four kinds.
 */
class ThreeDimensionalAssetTest extends TestCase
{
    use RefreshDatabase;

    private function department(): Department
    {
        return Department::firstOrCreate(['name' => 'Multimedia'], ['is_active' => true, 'is_system' => false]);
    }

    // ------------------------------------------------- one place decides

    public function test_a_3d_file_is_a_model_not_a_document(): void
    {
        $types = app(MediaTypeService::class);

        foreach (['scene.blend', 'rig.FBX', 'statue.obj', 'print.stl', 'web.glb', 'scene.gltf', 'idol.usdz'] as $name) {
            $this->assertSame('model', $types->forFilename($name), $name);
        }
    }

    public function test_the_other_kinds_are_unchanged(): void
    {
        $types = app(MediaTypeService::class);

        $this->assertSame('image', $types->forFilename('annakut.JPG'));
        $this->assertSame('video', $types->forFilename('katha.mp4'));
        $this->assertSame('audio', $types->forFilename('kirtan.mp3'));
        $this->assertSame('document', $types->forFilename('notes.pdf'));
        $this->assertSame('document', $types->forFilename('mystery.xyz'), 'An unknown kind stays a document.');
        $this->assertSame('document', $types->forFilename('noextension'));
    }

    /**
     * The five copies of this answer are gone. They had already drifted, and
     * adding a kind meant finding all of them.
     */
    public function test_nothing_keeps_its_own_copy_of_the_extension_lists(): void
    {
        $offenders = [];
        foreach ([base_path('app/Http/Controllers'), base_path('app/Mcp')] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) continue;
                $source = (string) file_get_contents($file->getPathname());
                // The giveaway is the video list, which every copy carried.
                if (str_contains($source, "'mkv'") && str_contains($source, "'webm'")) {
                    $offenders[] = $file->getFilename();
                }
            }
        }

        $this->assertSame([], $offenders, 'Extension lists belong in MediaTypeService alone.');
    }

    /** An administrator can regroup an extension without a migration. */
    public function test_the_grouping_is_configurable(): void
    {
        SystemSetting::put(MediaTypeService::SETTING, ['model' => ['blend', 'spline']]);

        $types = app(MediaTypeService::class);
        $this->assertSame('model', $types->forFilename('thing.spline'));
        $this->assertSame('document', $types->forFilename('old.fbx'), 'What was removed is no longer a model.');
    }

    // ------------------------------------- the database used to refuse it

    /**
     * media_files.type was enum('image','video','audio','document'), so the
     * database would have refused a model whatever the application said. The
     * same shape that made Department Admin unstorable in v20.00.
     */
    public function test_a_model_asset_can_actually_be_stored(): void
    {
        $file = MediaFile::create([
            'name' => 'Mandir.blend', 'type' => 'model', 'size' => 2048,
            'department_id' => $this->department()->id,
            'asset_status' => 'active', 'access_policy' => 'public',
            'file_path' => 'uploads/models/mandir.blend', 'tags' => [],
        ]);

        $this->assertSame('model', $file->fresh()->type);
    }

    public function test_every_kind_the_portal_understands_can_be_stored(): void
    {
        foreach (MediaTypeService::TYPES as $type) {
            $file = MediaFile::create([
                'name' => 'Asset.'.$type, 'type' => $type, 'size' => 10,
                'department_id' => $this->department()->id,
                'asset_status' => 'active', 'access_policy' => 'public',
                'file_path' => 'uploads/'.$type.'s/asset', 'tags' => [],
            ]);

            $this->assertSame($type, $file->fresh()->type, "A {$type} asset cannot be stored.");
        }
    }

    // --------------------------------------------- uploading one, and only

    public function test_a_3d_file_passes_preflight_by_default(): void
    {
        app(UploadPolicyService::class)->validateFile('Mandir.blend', 2048);

        $this->assertTrue(true, 'No exception: a .blend is accepted.');
    }

    /**
     * Widening a logical group must not widen upload policy. The review asked
     * for exactly this: 3D support "without weakening unrelated upload
     * controls".
     */
    public function test_regrouping_an_extension_does_not_make_it_uploadable(): void
    {
        SystemSetting::put(MediaTypeService::SETTING, ['model' => ['blend', 'exe']]);
        SystemSetting::put('upload.settings', ['allowed_extensions' => ['blend', 'jpg']]);

        $this->assertSame('model', app(MediaTypeService::class)->forFilename('virus.exe'));

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(UploadPolicyService::class)->validateFile('virus.exe', 10);
    }

    /** And an administrator who set their own allowed list keeps it. */
    public function test_a_chosen_allowed_list_is_not_widened_behind_anyones_back(): void
    {
        SystemSetting::put('upload.settings', ['allowed_extensions' => ['jpg', 'png']]);

        $allowed = app(UploadPolicyService::class)->settings()['allowed_extensions'];

        $this->assertSame(['jpg', 'png'], $allowed);
        $this->assertNotContains('blend', $allowed);
    }

    // ------------------------------------- F11 an empty list says it is empty

    /**
     * Publication correctly asked for Event and City and both lists were
     * empty, so there was nothing to choose and no sign of why. The refusal
     * now says which lists have nothing in them.
     */
    public function test_an_empty_master_list_is_named_when_publishing_is_refused(): void
    {
        SystemSetting::put('metadata.settings', ['required_fields' => ['event_id', 'city_id']]);

        $empty = app(\App\Services\MetadataRequirementService::class)->emptyListsFor();

        $this->assertContains('event', $empty, 'An empty Event list has to be reported as empty.');
        $this->assertContains('city', $empty);
    }

    /** A list with something in it is not reported. */
    public function test_a_populated_list_is_not_reported_as_empty(): void
    {
        SystemSetting::put('metadata.settings', ['required_fields' => ['event_id']]);
        \App\Models\MasterDataValue::create(['type' => 'event', 'name' => 'Annakut', 'is_active' => true]);

        $this->assertSame([], app(\App\Services\MetadataRequirementService::class)->emptyListsFor());
    }

    /** An inactive value is not something anyone can choose. */
    public function test_an_inactive_value_does_not_count(): void
    {
        SystemSetting::put('metadata.settings', ['required_fields' => ['event_id']]);
        \App\Models\MasterDataValue::create(['type' => 'event', 'name' => 'Retired', 'is_active' => false]);

        $this->assertContains('event', app(\App\Services\MetadataRequirementService::class)->emptyListsFor());
    }
}
