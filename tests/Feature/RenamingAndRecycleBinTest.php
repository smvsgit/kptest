<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MediaFile;
use App\Models\PortalRole;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rest of the 28 November 2026 list.
 *
 *   "roles and user na name changebal nathi"
 *   "recycle bin ne settings ma rakhva karta files ma rakhie ane roles
 *    specifc bin accesible thay"
 *   "nava update pachi home page j gayab che"
 *
 * The owner chose: open both names, bring the bin into Folders, and put Browse
 * back in the navigation while the folder workspace stays home.
 */
class RenamingAndRecycleBinTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::put('metadata.settings', ['required_fields' => []]);
    }

    private function department(string $name = 'Audio Video'): Department
    {
        return Department::firstOrCreate(['name' => $name], ['is_active' => true, 'is_system' => false]);
    }

    private function user(string $role = 'super-admin', ?Department $department = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'department_id' => ($department ?? $this->department())->id,
            'status' => 'active',
        ]);
    }

    // --------------------------------------------------- a person's own name

    public function test_a_super_admin_can_correct_a_name_and_an_email(): void
    {
        $person = $this->user('viewer');

        $this->actingAs($this->user())
            ->patchJson('/users/'.$person->id.'/profile', ['name' => 'Mayur Darji', 'email' => 'Mayur@Example.ORG'])
            ->assertOk()
            ->assertJsonPath('user.name', 'Mayur Darji');

        $person->refresh();
        $this->assertSame('Mayur Darji', $person->name);
        // Stored lower-cased, because it is what they sign in with.
        $this->assertSame('mayur@example.org', $person->email);
    }

    public function test_a_name_change_is_written_to_the_audit_trail_with_both_values(): void
    {
        $person = $this->user('viewer');
        $was = $person->name;

        $this->actingAs($this->user())
            ->patchJson('/users/'.$person->id.'/profile', ['name' => 'Corrected', 'email' => $person->email])
            ->assertOk();

        $entry = \App\Models\AuditLog::where('event', 'user.profile.updated')->latest('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame($was, $entry->context['before']['name']);
        $this->assertSame('Corrected', $entry->context['after']['name']);
    }

    public function test_an_email_cannot_be_taken_from_another_account(): void
    {
        $taken = $this->user('viewer');
        $person = $this->user('viewer');

        $this->actingAs($this->user())
            ->patchJson('/users/'.$person->id.'/profile', ['name' => $person->name, 'email' => $taken->email])
            ->assertStatus(422);

        $this->assertNotSame($taken->email, $person->fresh()->email);
    }

    public function test_only_a_super_admin_may_change_a_name(): void
    {
        $person = $this->user('viewer');

        $this->actingAs($this->user('department-admin'))
            ->patchJson('/users/'.$person->id.'/profile', ['name' => 'Theirs', 'email' => $person->email])
            ->assertStatus(403);
    }

    // ------------------------------------------------------- a role's name

    /**
     * A built-in role may be called something else; what it *is* does not move.
     * Nothing in the portal finds a role by its name - AuthController looks the
     * viewer role up by slug - so this is a label and only a label.
     */
    public function test_a_built_in_role_can_be_renamed_without_changing_what_it_is(): void
    {
        $role = PortalRole::where('is_builtin', true)->where('base_role', 'viewer')->firstOrFail();
        $slug = $role->slug;

        $this->actingAs($this->user())->patchJson('/portal-roles/'.$role->id, [
            'name' => 'Darshan Viewer',
            'base_role' => $role->base_role,
            'page_access' => $role->page_access ?: ['browse' => true],
            'permissions' => $role->permissions ?: [],
            'is_active' => true,
        ])->assertOk();

        $role->refresh();
        $this->assertSame('Darshan Viewer', $role->name);
        $this->assertSame($slug, $role->slug, 'The slug is what the portal uses; it must not move.');
        $this->assertSame('viewer', $role->base_role);
        $this->assertTrue((bool) $role->is_builtin);
    }

    public function test_a_built_in_role_still_cannot_change_its_base_or_be_switched_off(): void
    {
        $role = PortalRole::where('is_builtin', true)->where('base_role', 'viewer')->firstOrFail();

        $this->actingAs($this->user())->patchJson('/portal-roles/'.$role->id, [
            'name' => $role->name,
            'base_role' => 'super-admin',
            'page_access' => $role->page_access ?: ['browse' => true],
            'is_active' => true,
        ])->assertStatus(422);

        $this->assertSame('viewer', $role->fresh()->base_role);
    }

    // ------------------------------------------------------- the Recycle Bin

    /**
     * The bin moved into the Folders screen, but who may open it did not
     * change: a Department Admin sees their own department and nobody below
     * them sees it at all.
     */
    public function test_a_department_admin_sees_only_their_own_departments_bin(): void
    {
        $mine = $this->department();
        $theirs = $this->department('Website');

        $ours = $this->trashed('ours.png', $mine);
        $this->trashed('theirs.png', $theirs);

        $response = $this->actingAs($this->user('department-admin', $mine))
            ->getJson('/files/recycle-bin/items')
            ->assertOk();

        $names = array_column($response->json('items'), 'name');
        $this->assertSame(['ours.png'], $names);
        $this->assertSame($ours->id, $response->json('items.0.id'));
    }

    public function test_an_operator_cannot_open_the_recycle_bin(): void
    {
        $this->trashed('hidden.png');

        $this->actingAs($this->user('department-operator'))
            ->getJson('/files/recycle-bin/items')
            ->assertStatus(403);
    }

    public function test_only_a_super_admin_may_delete_permanently(): void
    {
        $file = $this->trashed('doomed.png');

        $this->actingAs($this->user('department-admin'))
            ->deleteJson('/files/recycle-bin/'.$file->id.'/permanent')
            ->assertStatus(403);

        $this->assertNotNull(MediaFile::onlyTrashed()->find($file->id));
    }

    private function trashed(string $name, ?Department $department = null): MediaFile
    {
        $file = MediaFile::create([
            'name' => $name, 'type' => 'image', 'size' => 10,
            'department_id' => ($department ?? $this->department())->id,
            'access_policy' => 'public',
            'file_path' => 'uploads/images/'.\Illuminate\Support\Str::uuid().'.png',
        ]);
        $file->delete();

        return $file;
    }
}
