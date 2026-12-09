<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MediaFolder;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\ProjectNamingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The 7 December project-root naming addendum (review F30).
 *
 * New project roots follow YYYY_ProjectName_Department_AzureID. The addendum
 * is explicit that it applies to new roots and that historical records are not
 * renamed, so the portal advises rather than refuses unless an administrator
 * chooses otherwise, and nothing rewrites a folder that already exists.
 */
class ProjectNamingTest extends TestCase
{
    use RefreshDatabase;

    private function department(): Department
    {
        return Department::firstOrCreate(['name' => 'Multimedia'], ['is_active' => true, 'is_system' => false]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => 'department-admin', 'department_id' => $this->department()->id, 'status' => 'active',
        ]);
    }

    public function test_the_convention_is_recognised(): void
    {
        $naming = app(ProjectNamingService::class);

        $this->assertTrue($naming->matches('2026_Annakut_Multimedia_AZ-4821'));
        $this->assertTrue($naming->matches('2024_GurupurnimaFilm_Translation_12345'));
    }

    public function test_a_name_outside_the_convention_is_recognised_as_such(): void
    {
        $naming = app(ProjectNamingService::class);

        foreach ([
            'Projects',                              // the old shape
            '2026_Annakut_Multimedia',               // three parts
            '2026_Annakut_Multimedia_AZ_4821',       // five
            '26_Annakut_Multimedia_AZ-4821',         // not a year
            '1990_Annakut_Multimedia_AZ-4821',       // before the archive existed
            '2026__Multimedia_AZ-4821',              // an empty part
        ] as $name) {
            $this->assertFalse($naming->matches($name), $name);
        }
    }

    public function test_a_conforming_name_can_be_built_from_its_parts(): void
    {
        $this->assertSame(
            '2026_AnnakutFilm_Multimedia_AZ-4821',
            app(ProjectNamingService::class)->build(2026, 'Annakut Film', 'Multimedia', 'AZ-4821')
        );
    }

    // -------------------------------------------- what it does to the portal

    /** A root that does not conform is created, with a word of advice. */
    public function test_a_non_conforming_root_is_allowed_and_advised_against(): void
    {
        $response = $this->actingAs($this->admin())
            ->postJson('/folders', ['name' => 'Annakut 2026', 'department_id' => $this->department()->id])
            ->assertSuccessful();

        $this->assertNotNull($response->json('naming_advice'));
        $this->assertDatabaseHas('media_folders', ['name' => 'Annakut 2026']);
    }

    public function test_a_conforming_root_is_created_without_comment(): void
    {
        $response = $this->actingAs($this->admin())
            ->postJson('/folders', ['name' => '2026_Annakut_Multimedia_AZ-4821', 'department_id' => $this->department()->id])
            ->assertSuccessful();

        $this->assertNull($response->json('naming_advice'));
    }

    /** A folder inside a project is not a project root and is left alone. */
    public function test_a_child_folder_is_not_held_to_the_convention(): void
    {
        $parent = MediaFolder::create([
            'department_id' => $this->department()->id, 'parent_id' => null,
            'name' => '2026_Annakut_Multimedia_AZ-4821', 'is_active' => true,
            'created_by' => $this->admin()->id,
        ]);

        $response = $this->actingAs($this->admin())
            ->postJson('/folders', [
                'name' => 'Photos', 'parent_id' => $parent->id, 'department_id' => $this->department()->id,
            ])->assertSuccessful();

        $this->assertNull($response->json('naming_advice'));
    }

    /** An administrator may require it, and then it is refused. */
    public function test_an_administrator_can_require_the_convention(): void
    {
        SystemSetting::put(ProjectNamingService::SETTING, ['mode' => 'require']);

        $this->actingAs($this->admin())
            ->postJson('/folders', ['name' => 'Annakut 2026', 'department_id' => $this->department()->id])
            ->assertStatus(422);

        $this->assertDatabaseMissing('media_folders', ['name' => 'Annakut 2026']);
    }

    /** And may switch the advice off entirely. */
    public function test_the_advice_can_be_switched_off(): void
    {
        SystemSetting::put(ProjectNamingService::SETTING, ['mode' => 'off']);

        $response = $this->actingAs($this->admin())
            ->postJson('/folders', ['name' => 'Annakut 2026', 'department_id' => $this->department()->id])
            ->assertSuccessful();

        $this->assertNull($response->json('naming_advice'));
    }

    /**
     * The addendum says historical records are not renamed. Nothing here may
     * touch a folder that already exists, whatever mode is in force.
     */
    public function test_an_existing_folder_is_never_renamed(): void
    {
        $existing = MediaFolder::create([
            'department_id' => $this->department()->id, 'parent_id' => null,
            'name' => 'Projects', 'is_active' => true, 'created_by' => $this->admin()->id,
        ]);

        SystemSetting::put(ProjectNamingService::SETTING, ['mode' => 'require']);

        $this->actingAs($this->admin())->getJson('/folders?department_id='.$this->department()->id)->assertSuccessful();

        $this->assertSame('Projects', $existing->fresh()->name);
    }
}
