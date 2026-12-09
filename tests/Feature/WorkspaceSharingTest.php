<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\MediaShare;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Workspace;
use App\Services\MediaAccessService;
use App\Services\RecycleRetentionService;
use App\Services\SharingService;
use App\Services\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Workspaces (F25) and explicit sharing (F26).
 *
 * The review's two complaints were that there was no workspace architecture
 * beyond departments, and that the role picker offered the v01.00 four with
 * no Member, no External Member and no direct sharing. The tests that matter
 * here are the denials: an external member seeing nothing, a child share
 * overriding the folder it is in, and a workspace rule not leaking into the
 * workspace next door.
 */
class WorkspaceSharingTest extends TestCase
{
    use RefreshDatabase;

    private Department $multimedia;

    private Department $accounts;

    private function setUpDepartments(): void
    {
        $this->multimedia = Department::create(['name' => 'Multimedia', 'is_active' => true]);
        $this->accounts = Department::create(['name' => 'Accounts', 'is_active' => true]);
    }

    private function user(string $role, ?Department $department = null, ?string $email = null): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $email ?: $role.uniqid().'@example.test',
            'password' => bcrypt('secret'), 'role' => $role,
            'department_id' => $department?->id, 'is_active' => true, 'status' => 'active',
        ]);
    }

    private function asset(Department $department, string $policy = 'protected', ?int $folderId = null, ?User $owner = null): MediaFile
    {
        return MediaFile::create([
            'name' => 'clip'.uniqid().'.mp4', 'type' => 'video', 'size' => 10,
            'department_id' => $department->id, 'folder_id' => $folderId,
            'file_path' => 'uploads/videos/clip.mp4', 'asset_status' => 'active',
            'access_policy' => $policy, 'download_allowed' => true,
            'uploaded_by' => $owner?->id, 'owner_user_id' => $owner?->id,
        ]);
    }

    // ------------------------------------------------------- F25 workspaces

    public function test_an_upgrade_leaves_one_workspace_holding_every_department(): void
    {
        $this->setUpDepartments();

        $default = app(WorkspaceService::class)->default();

        $this->assertNotNull($default);
        $this->assertTrue($default->is_default);
        // Departments created after the migration still resolve to it.
        $this->assertSame($default->id, app(WorkspaceService::class)->forDepartment($this->multimedia->id)->id);
    }

    public function test_a_workspace_setting_applies_only_to_its_own_departments(): void
    {
        $this->setUpDepartments();
        $second = Workspace::create(['name' => 'Accounts workspace', 'slug' => 'accounts', 'settings' => ['retention_days' => 7]]);
        $this->accounts->forceFill(['workspace_id' => $second->id])->save();

        SystemSetting::put('recycle.retention', ['retention_days' => 30]);
        $workspaces = app(WorkspaceService::class);

        $this->assertSame(7, $workspaces->retentionDays($this->accounts->id));
        $this->assertSame(30, $workspaces->retentionDays($this->multimedia->id));
    }

    public function test_a_setting_a_workspace_has_not_answered_falls_back_to_the_portal(): void
    {
        $this->setUpDepartments();
        $second = Workspace::create(['name' => 'Second', 'slug' => 'second', 'settings' => ['retention_days' => 7]]);
        $this->accounts->forceFill(['workspace_id' => $second->id])->save();

        $this->assertSame(
            ['year'],
            app(WorkspaceService::class)->requiredFields($this->accounts->id, ['year']),
        );
    }

    public function test_the_purge_measures_each_asset_against_its_own_workspace(): void
    {
        $this->setUpDepartments();
        $slow = Workspace::create(['name' => 'Slow', 'slug' => 'slow', 'settings' => ['retention_days' => 90]]);
        $this->accounts->forceFill(['workspace_id' => $slow->id])->save();
        SystemSetting::put('recycle.retention', ['retention_days' => 30, 'max_per_run' => 100]);

        $quick = $this->asset($this->multimedia);
        $kept = $this->asset($this->accounts);
        foreach ([$quick, $kept] as $file) {
            $file->delete();
            $file->forceFill(['deleted_at' => now()->subDays(45)])->save();
        }

        $result = app(RecycleRetentionService::class)->run();

        $this->assertSame(1, $result['purged']);
        $this->assertNull(MediaFile::withTrashed()->find($quick->id));
        $this->assertNotNull(MediaFile::withTrashed()->find($kept->id));
    }

    public function test_only_a_super_admin_manages_workspaces(): void
    {
        $this->setUpDepartments();

        $this->actingAs($this->user('department-admin', $this->multimedia))->getJson('/settings/workspaces')->assertForbidden();
        $this->actingAs($this->user('super-admin', $this->multimedia))->getJson('/settings/workspaces')->assertOk();
    }

    public function test_a_workspace_holding_departments_is_not_deleted(): void
    {
        $this->setUpDepartments();
        $second = Workspace::create(['name' => 'Second', 'slug' => 'second']);
        $this->accounts->forceFill(['workspace_id' => $second->id])->save();

        $this->actingAs($this->user('super-admin', $this->multimedia))
            ->deleteJson("/settings/workspaces/{$second->id}")
            ->assertStatus(422);
    }

    // ---------------------------------------------------------- F26 sharing

    public function test_an_external_member_sees_nothing_until_something_is_shared(): void
    {
        $this->setUpDepartments();
        $external = $this->user('external-member', $this->multimedia);
        $public = $this->asset($this->multimedia, 'public');

        $access = app(MediaAccessService::class);
        $this->assertFalse($access->canSeeMetadata($public, $external));
        $this->assertSame(0, $access->applyVisibility(MediaFile::query(), $external)->count());

        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $public->id, 'user_id' => $external->id, 'permission' => 'view']);
        app()->forgetInstance(SharingService::class);

        $this->assertTrue(app(MediaAccessService::class)->canSeeMetadata($public, $external->fresh()));
        $this->assertSame(1, app(MediaAccessService::class)->applyVisibility(MediaFile::query(), $external->fresh())->count());
    }

    public function test_a_folder_share_reaches_everything_inside_it(): void
    {
        $this->setUpDepartments();
        $external = $this->user('external-member', $this->multimedia);
        $root = MediaFolder::create(['department_id' => $this->multimedia->id, 'name' => 'Project']);
        $deep = MediaFolder::create(['department_id' => $this->multimedia->id, 'parent_id' => $root->id, 'name' => 'Scene 1']);
        $asset = $this->asset($this->multimedia, 'private', $deep->id);

        MediaShare::create(['shareable_type' => 'folder', 'shareable_id' => $root->id, 'user_id' => $external->id, 'permission' => 'view']);

        $this->assertSame('view', app(SharingService::class)->permissionFor($external, $asset));
        $this->assertTrue(app(MediaAccessService::class)->canPreview($asset, $external));
        // A view share is not a download share.
        $this->assertFalse(app(MediaAccessService::class)->canDownload($asset, $external));
    }

    public function test_a_share_on_one_file_overrides_the_folder_it_sits_in(): void
    {
        $this->setUpDepartments();
        $external = $this->user('external-member', $this->multimedia);
        $folder = MediaFolder::create(['department_id' => $this->multimedia->id, 'name' => 'Project']);
        $open = $this->asset($this->multimedia, 'private', $folder->id);
        $closed = $this->asset($this->multimedia, 'private', $folder->id);

        MediaShare::create(['shareable_type' => 'folder', 'shareable_id' => $folder->id, 'user_id' => $external->id, 'permission' => 'download']);
        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $closed->id, 'user_id' => $external->id, 'permission' => 'none']);

        $sharing = app(SharingService::class);
        $this->assertSame('download', $sharing->permissionFor($external, $open));
        $this->assertSame('none', $sharing->permissionFor($external, $closed));

        $visible = app(MediaAccessService::class)->applyVisibility(MediaFile::query(), $external)->pluck('id')->all();
        $this->assertSame([$open->id], $visible);
    }

    public function test_the_nearer_folder_wins_over_the_one_above_it(): void
    {
        $this->setUpDepartments();
        $external = $this->user('external-member', $this->multimedia);
        $root = MediaFolder::create(['department_id' => $this->multimedia->id, 'name' => 'Project']);
        $scene = MediaFolder::create(['department_id' => $this->multimedia->id, 'parent_id' => $root->id, 'name' => 'Scene 1']);
        $asset = $this->asset($this->multimedia, 'private', $scene->id);

        MediaShare::create(['shareable_type' => 'folder', 'shareable_id' => $root->id, 'user_id' => $external->id, 'permission' => 'download']);
        MediaShare::create(['shareable_type' => 'folder', 'shareable_id' => $scene->id, 'user_id' => $external->id, 'permission' => 'view']);

        $this->assertSame('view', app(SharingService::class)->permissionFor($external, $asset));
    }

    public function test_an_expired_share_grants_nothing(): void
    {
        $this->setUpDepartments();
        $external = $this->user('external-member', $this->multimedia);
        $asset = $this->asset($this->multimedia, 'public');

        MediaShare::create([
            'shareable_type' => 'file', 'shareable_id' => $asset->id, 'user_id' => $external->id,
            'permission' => 'download', 'expires_at' => now()->subDay(),
        ]);

        $this->assertSame('none', app(SharingService::class)->permissionFor($external, $asset));
        $this->assertFalse(app(MediaAccessService::class)->canSeeMetadata($asset, $external));
    }

    public function test_a_share_reaches_through_a_group(): void
    {
        $this->setUpDepartments();
        $member = $this->user('member', $this->accounts);
        $group = UserGroup::create(['name' => 'Editors', 'is_active' => true]);
        $group->members()->attach($member->id);
        $asset = $this->asset($this->multimedia, 'private');

        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $asset->id, 'user_group_id' => $group->id, 'permission' => 'download']);

        $this->assertTrue(app(MediaAccessService::class)->canDownload($asset, $member));
    }

    public function test_being_in_two_groups_does_not_take_access_away(): void
    {
        $this->setUpDepartments();
        $member = $this->user('member', $this->accounts);
        $generous = UserGroup::create(['name' => 'Editors', 'is_active' => true]);
        $mean = UserGroup::create(['name' => 'Interns', 'is_active' => true]);
        $generous->members()->attach($member->id);
        $mean->members()->attach($member->id);
        $asset = $this->asset($this->multimedia, 'private');

        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $asset->id, 'user_group_id' => $generous->id, 'permission' => 'download']);
        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $asset->id, 'user_group_id' => $mean->id, 'permission' => 'none']);

        $this->assertSame('download', app(SharingService::class)->permissionFor($member, $asset));
    }

    public function test_a_member_of_the_owning_department_does_not_lose_sight_of_a_denied_file(): void
    {
        $this->setUpDepartments();
        $colleague = $this->user('member', $this->multimedia);
        $folder = MediaFolder::create(['department_id' => $this->multimedia->id, 'name' => 'Project']);
        $asset = $this->asset($this->multimedia, 'private', $folder->id);

        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $asset->id, 'user_id' => $colleague->id, 'permission' => 'none']);

        // The share says no, but they could already see it as a colleague.
        $visible = app(MediaAccessService::class)->applyVisibility(MediaFile::query(), $colleague)->pluck('id')->all();
        $this->assertSame([$asset->id], $visible);
    }

    public function test_only_someone_holding_an_asset_may_share_it(): void
    {
        $this->setUpDepartments();
        $owner = $this->user('department-operator', $this->multimedia);
        $stranger = $this->user('department-operator', $this->accounts);
        $recipient = $this->user('member', $this->accounts);
        $asset = $this->asset($this->multimedia, 'protected', null, $owner);

        $body = ['user_id' => $recipient->id, 'permission' => 'view'];

        $this->actingAs($stranger)->postJson("/shares/file/{$asset->id}", $body)->assertForbidden();
        $this->actingAs($owner)->postJson("/shares/file/{$asset->id}", $body)->assertCreated();
    }

    public function test_a_share_needs_exactly_one_recipient(): void
    {
        $this->setUpDepartments();
        $admin = $this->user('super-admin', $this->multimedia);
        $recipient = $this->user('member', $this->accounts);
        $group = UserGroup::create(['name' => 'Editors', 'is_active' => true]);
        $asset = $this->asset($this->multimedia);

        $this->actingAs($admin)->postJson("/shares/file/{$asset->id}", ['permission' => 'view'])->assertStatus(422);
        $this->actingAs($admin)->postJson("/shares/file/{$asset->id}", [
            'user_id' => $recipient->id, 'user_group_id' => $group->id, 'permission' => 'view',
        ])->assertStatus(422);
    }

    public function test_shared_with_me_lists_what_reached_this_person(): void
    {
        $this->setUpDepartments();
        $member = $this->user('member', $this->accounts);
        $shared = $this->asset($this->multimedia, 'private');
        $this->asset($this->multimedia, 'private');

        MediaShare::create(['shareable_type' => 'file', 'shareable_id' => $shared->id, 'user_id' => $member->id, 'permission' => 'view']);

        $response = $this->actingAs($member)->getJson('/shares/with-me');
        $response->assertOk();
        $this->assertSame([$shared->id], array_column($response->json('files'), 'id'));
    }

    public function test_the_role_picker_offers_member_and_external_member(): void
    {
        $this->setUpDepartments();
        $admin = $this->user('super-admin', $this->multimedia);
        $target = $this->user('member', $this->accounts);

        // Both new roles are selectable; before F26 the endpoint knew four.
        // It answers with a redirect, so the stored value is what to assert.
        foreach (['external-member', 'member'] as $role) {
            $this->actingAs($admin)
                ->patch("/users/{$target->id}/role", ['role' => $role])
                ->assertSessionHasNoErrors();
            $this->assertSame($role, $target->fresh()->role);
            // The matching built-in portal role is attached, so page access
            // follows the role rather than being left on the old one.
            $this->assertSame($role, $target->fresh()->portalRole?->slug);
        }
    }

    public function test_an_external_member_has_no_request_route(): void
    {
        $this->setUpDepartments();
        $external = $this->user('external-member', $this->multimedia);
        $asset = $this->asset($this->multimedia, 'protected');

        $this->assertFalse(app(MediaAccessService::class)->canRequest($asset, $external));
        $this->assertFalse($external->canAccessPage('access'));
        $this->assertTrue($external->canAccessPage('browse'));
    }
}
