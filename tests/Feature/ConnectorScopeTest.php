<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\IntegrationConnection;
use App\Models\IntegrationScope;
use App\Models\IntegrationScopeItem;
use App\Models\MediaFile;
use App\Models\MediaSource;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Workspace;
use App\Services\RemoteFolderClient;
use App\Services\ScopeIndexService;
use App\Services\SourceFailoverService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Approved connector scopes (F27) and reference assets (F43).
 *
 * The connector client is swapped for one that answers from an array, which
 * is the whole reason RemoteFolderClient has a single method: everything the
 * review actually asked about - recursion within the approved folder, never
 * above it, the caps, the pruning, the search gates, removal - is real code
 * under test, and only "ask Google for the children of this folder" is faked.
 */
class ConnectorScopeTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private function setUpPortal(): void
    {
        $this->department = Department::create(['name' => 'Multimedia', 'is_active' => true]);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin'.uniqid().'@example.test', 'password' => bcrypt('secret'),
            'role' => 'super-admin', 'department_id' => $this->department->id, 'is_active' => true, 'status' => 'active',
        ]);
    }

    private function connection(): IntegrationConnection
    {
        return IntegrationConnection::create([
            'name' => 'Team Drive', 'type' => 'google-drive', 'is_active' => true,
            'sync_frequency_minutes' => 60, 'storage_warning_percent' => 90, 'status' => 'healthy',
        ]);
    }

    /** A folder tree the fake client answers from. */
    private function useFakeDrive(array $tree): void
    {
        $this->app->bind(RemoteFolderClient::class, fn () => new class($tree) implements RemoteFolderClient {
            public array $asked = [];

            public function __construct(private array $tree) {}

            public function children(IntegrationConnection $connection, string $folderId): array
            {
                $this->asked[] = $folderId;

                return $this->tree[$folderId] ?? [];
            }

            public function folderName(IntegrationConnection $connection, string $folderId): ?string
            {
                return 'Approved '.$folderId;
            }
        });
    }

    private function item(string $id, string $name, bool $folder = false): array
    {
        return ['remote_id' => $id, 'name' => $name, 'is_folder' => $folder, 'mime_type' => $folder ? 'application/vnd.google-apps.folder' : 'image/jpeg', 'size' => $folder ? null : 100, 'web_url' => 'https://drive.example/'.$id, 'modified_at' => null];
    }

    // ------------------------------------------------------------- F27

    public function test_indexing_walks_the_approved_folder_and_everything_inside_it(): void
    {
        $this->setUpPortal();
        $connection = $this->connection();
        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved', 'path' => 'Approved']);

        $this->useFakeDrive([
            'root' => [$this->item('a', 'Shibir', true), $this->item('f1', 'cover.jpg')],
            'a' => [$this->item('b', 'Day 1', true), $this->item('f2', 'stage.jpg')],
            'b' => [$this->item('f3', 'aarti.jpg')],
        ]);

        $result = app(ScopeIndexService::class)->index($scope, app(RemoteFolderClient::class));

        $this->assertSame(5, $result['indexed']);
        $this->assertNull($result['error']);
        $this->assertFalse($result['truncated']);
        $this->assertSame(3, $result['depth']);

        $deepest = IntegrationScopeItem::where('remote_id', 'f3')->firstOrFail();
        $this->assertSame('Approved/Shibir/Day 1/aarti.jpg', $deepest->path);
        $this->assertSame(5, (int) $scope->fresh()->item_count);
    }

    public function test_indexing_never_asks_for_anything_above_the_approved_folder(): void
    {
        $this->setUpPortal();
        $connection = $this->connection();
        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved']);

        $this->useFakeDrive([
            'root' => [$this->item('a', 'Inside', true)],
            'a' => [],
            // Deliberately reachable in the fake, and deliberately never asked for.
            'parent' => [$this->item('secret', 'Not ours')],
        ]);

        $client = app(RemoteFolderClient::class);
        app(ScopeIndexService::class)->index($scope, $client);

        $this->assertSame(['root', 'a'], $client->asked);
        $this->assertSame(0, IntegrationScopeItem::where('remote_id', 'secret')->count());
    }

    public function test_something_removed_at_the_far_end_stops_being_findable(): void
    {
        $this->setUpPortal();
        $connection = $this->connection();
        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved']);

        $this->useFakeDrive(['root' => [$this->item('f1', 'keep.jpg'), $this->item('f2', 'gone.jpg')]]);
        app(ScopeIndexService::class)->index($scope, app(RemoteFolderClient::class));
        $this->assertSame(2, IntegrationScopeItem::count());

        $this->useFakeDrive(['root' => [$this->item('f1', 'keep.jpg')]]);
        $result = app(ScopeIndexService::class)->index($scope, app(RemoteFolderClient::class));

        $this->assertSame(1, $result['removed']);
        $this->assertSame(0, IntegrationScopeItem::where('remote_id', 'f2')->count());
    }

    public function test_a_failed_run_does_not_delete_the_index_it_could_not_confirm(): void
    {
        $this->setUpPortal();
        $connection = $this->connection();
        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved']);

        $this->useFakeDrive(['root' => [$this->item('f1', 'keep.jpg'), $this->item('f2', 'also.jpg')]]);
        app(ScopeIndexService::class)->index($scope, app(RemoteFolderClient::class));

        $broken = new class implements RemoteFolderClient {
            public function children(IntegrationConnection $connection, string $folderId): array
            {
                throw new \RuntimeException('Drive is unreachable.');
            }

            public function folderName(IntegrationConnection $connection, string $folderId): ?string { return null; }
        };

        $result = app(ScopeIndexService::class)->index($scope, $broken);

        $this->assertNotNull($result['error']);
        $this->assertSame(0, $result['removed']);
        $this->assertSame(2, IntegrationScopeItem::count());
        $this->assertNotNull($scope->fresh()->last_error);
    }

    public function test_search_reaches_only_approved_scopes_marked_for_search(): void
    {
        $this->setUpPortal();
        $admin = $this->admin();
        $connection = $this->connection();
        $on = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'on', 'name' => 'Open', 'include_in_search' => true]);
        $off = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'off', 'name' => 'Quiet', 'include_in_search' => false]);

        foreach ([$on, $off] as $scope) {
            IntegrationScopeItem::create([
                'integration_scope_id' => $scope->id, 'remote_id' => 'f'.$scope->id,
                'name' => 'aarti.jpg', 'is_folder' => false, 'parent_remote_id' => $scope->remote_id,
            ]);
        }

        $results = app(ScopeIndexService::class)->search($admin, 'aarti');

        $this->assertCount(1, $results);
        $this->assertSame('Open', $results[0]['scope']);
        $this->assertSame('connector', $results[0]['source']);
    }

    public function test_connector_search_is_on_by_default_and_can_be_switched_off(): void
    {
        $this->setUpPortal();
        $admin = $this->admin();
        $connection = $this->connection();
        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved']);
        IntegrationScopeItem::create(['integration_scope_id' => $scope->id, 'remote_id' => 'f1', 'name' => 'aarti.jpg', 'parent_remote_id' => 'root']);

        $this->assertTrue(app(ScopeIndexService::class)->searchEnabled());
        $this->assertCount(1, app(ScopeIndexService::class)->search($admin, 'aarti'));

        SystemSetting::put('search.settings', ['include_connectors' => false]);
        $this->assertSame([], app(ScopeIndexService::class)->search($admin, 'aarti'));
    }

    public function test_a_workspace_that_may_not_use_a_connector_does_not_search_it(): void
    {
        $this->setUpPortal();
        $connection = $this->connection();
        $other = IntegrationConnection::create([
            'name' => 'Other Drive', 'type' => 'google-drive', 'is_active' => true,
            'sync_frequency_minutes' => 60, 'storage_warning_percent' => 90, 'status' => 'healthy',
        ]);
        // This workspace may use only the other connection.
        $workspace = Workspace::create(['name' => 'Restricted', 'slug' => 'restricted', 'settings' => ['connector_ids' => [$other->id]]]);
        $this->department->forceFill(['workspace_id' => $workspace->id])->save();
        $user = $this->admin();

        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved']);
        IntegrationScopeItem::create(['integration_scope_id' => $scope->id, 'remote_id' => 'f1', 'name' => 'aarti.jpg', 'parent_remote_id' => 'root']);

        $this->assertSame([], app(ScopeIndexService::class)->search($user, 'aarti'));
    }

    public function test_withdrawing_an_approval_removes_what_it_indexed(): void
    {
        $this->setUpPortal();
        $admin = $this->admin();
        $connection = $this->connection();
        $scope = IntegrationScope::create(['integration_connection_id' => $connection->id, 'remote_id' => 'root', 'name' => 'Approved']);
        IntegrationScopeItem::create(['integration_scope_id' => $scope->id, 'remote_id' => 'f1', 'name' => 'aarti.jpg', 'parent_remote_id' => 'root']);

        $this->actingAs($admin)->deleteJson("/settings/connector-scopes/{$scope->id}")->assertOk();

        $this->assertSame(0, IntegrationScope::count());
        $this->assertSame(0, IntegrationScopeItem::count());
        $this->assertSame([], app(ScopeIndexService::class)->search($admin, 'aarti'));
    }

    public function test_only_a_super_admin_approves_a_folder(): void
    {
        $this->setUpPortal();
        $connection = $this->connection();
        $operator = User::create([
            'name' => 'Op', 'email' => 'op@example.test', 'password' => bcrypt('secret'),
            'role' => 'department-admin', 'department_id' => $this->department->id, 'is_active' => true, 'status' => 'active',
        ]);
        $this->useFakeDrive([]);

        $this->actingAs($operator)
            ->postJson('/settings/connector-scopes', ['integration_connection_id' => $connection->id, 'remote_id' => 'root'])
            ->assertForbidden();

        $this->actingAs($this->admin())
            ->postJson('/settings/connector-scopes', ['integration_connection_id' => $connection->id, 'remote_id' => 'root'])
            ->assertCreated();

        // Default on, as the extension asks.
        $this->assertTrue(IntegrationScope::firstOrFail()->include_in_search);
    }

    public function test_a_folder_cannot_be_approved_on_a_connector_that_has_no_folders(): void
    {
        $this->setUpPortal();
        $youtube = IntegrationConnection::create([
            'name' => 'Channel', 'type' => 'youtube', 'is_active' => true,
            'sync_frequency_minutes' => 60, 'storage_warning_percent' => 90, 'status' => 'healthy',
        ]);
        $this->useFakeDrive([]);

        $this->actingAs($this->admin())
            ->postJson('/settings/connector-scopes', ['integration_connection_id' => $youtube->id, 'remote_id' => 'root'])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------- F43

    private function asset(): MediaFile
    {
        return MediaFile::create([
            'name' => 'clip'.uniqid().'.mp4', 'type' => 'video', 'size' => 10,
            'department_id' => $this->department->id, 'file_path' => 'uploads/videos/clip.mp4',
            'asset_status' => 'active', 'access_policy' => 'public', 'download_allowed' => true,
        ]);
    }

    /**
     * Every stored asset already has one source: the model creates a primary
     * local one on save. These tests work with that rather than around it,
     * because it is what the failover will meet in production.
     */
    private function primaryOf(MediaFile $media): MediaSource
    {
        return $media->sources()->where('is_primary', true)->firstOrFail();
    }

    public function test_a_broken_primary_falls_over_to_a_working_source(): void
    {
        $this->setUpPortal();
        $asset = $this->asset();
        $connection = $this->connection();
        $primary = $this->primaryOf($asset);
        $primary->update(['status' => 'broken', 'broken_detected_at' => now()]);
        $backup = MediaSource::create(['media_file_id' => $asset->id, 'integration_connection_id' => $connection->id, 'type' => 'google-drive', 'locator' => 'https://drive.example/d/x/view', 'is_primary' => false, 'is_enabled' => true, 'status' => 'healthy']);

        $resolved = app(SourceFailoverService::class)->resolve($asset, $primary);

        $this->assertTrue($resolved['fell_back']);
        $this->assertSame($backup->id, $resolved['source']->id);
        $this->assertSame($primary->id, $resolved['from']->id);
    }

    public function test_a_working_primary_is_used_as_asked(): void
    {
        $this->setUpPortal();
        $asset = $this->asset();
        $primary = $this->primaryOf($asset);
        MediaSource::create(['media_file_id' => $asset->id, 'type' => 'nas', 'locator' => 'a/b.mp4', 'is_primary' => false, 'is_enabled' => true, 'status' => 'healthy']);

        $resolved = app(SourceFailoverService::class)->resolve($asset, $primary);

        $this->assertFalse($resolved['fell_back']);
        $this->assertSame($primary->id, $resolved['source']->id);
    }

    public function test_an_unchecked_source_is_preferred_to_a_broken_one(): void
    {
        $this->setUpPortal();
        $asset = $this->asset();
        $broken = $this->primaryOf($asset);
        $broken->update(['status' => 'broken']);
        MediaSource::create(['media_file_id' => $asset->id, 'type' => 'nas', 'locator' => 'b.mp4', 'is_primary' => false, 'is_enabled' => true, 'status' => 'broken']);
        $unchecked = MediaSource::create(['media_file_id' => $asset->id, 'type' => 'nas', 'locator' => 'c.mp4', 'is_primary' => false, 'is_enabled' => true, 'status' => 'unknown']);

        $this->assertSame($unchecked->id, app(SourceFailoverService::class)->resolve($asset, $broken)['source']->id);
    }

    public function test_when_everything_is_broken_nothing_pretends_otherwise(): void
    {
        $this->setUpPortal();
        $asset = $this->asset();
        $primary = $this->primaryOf($asset);
        $primary->update(['status' => 'broken']);
        MediaSource::create(['media_file_id' => $asset->id, 'type' => 'nas', 'locator' => 'b.mp4', 'is_primary' => false, 'is_enabled' => true, 'status' => 'broken']);

        $resolved = app(SourceFailoverService::class)->resolve($asset, $primary);

        $this->assertFalse($resolved['fell_back']);
        $this->assertSame($primary->id, $resolved['source']->id);
    }

    public function test_the_related_graph_reads_a_relation_from_either_end(): void
    {
        $this->setUpPortal();
        $one = $this->asset();
        $two = $this->asset();
        $three = $this->asset();

        // Stored one way only, as ContentOrganizationController writes it.
        DB::table('media_related_assets')->insert([
            ['media_file_id' => $one->id, 'related_media_file_id' => $two->id, 'relation_type' => 'related', 'created_at' => now(), 'updated_at' => now()],
            ['media_file_id' => $three->id, 'related_media_file_id' => $two->id, 'relation_type' => 'related', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $graph = app(SourceFailoverService::class)->relatedGraph($one, 2);

        $this->assertSame([$one->id, $two->id, $three->id], array_column($graph['nodes'], 'id'));
        $this->assertCount(2, $graph['edges']);
        $this->assertTrue(collect($graph['nodes'])->firstWhere('id', $one->id)['is_root']);
    }

    public function test_the_related_graph_shows_only_assets_the_person_may_see(): void
    {
        $this->setUpPortal();
        $accounts = Department::create(['name' => 'Accounts', 'is_active' => true]);
        $member = User::create([
            'name' => 'Member', 'email' => 'member@example.test', 'password' => bcrypt('secret'),
            'role' => 'member', 'department_id' => $accounts->id, 'is_active' => true, 'status' => 'active',
        ]);

        $visible = $this->asset();
        $private = $this->asset();
        $private->update(['access_policy' => 'private']);

        DB::table('media_related_assets')->insert([
            'media_file_id' => $visible->id, 'related_media_file_id' => $private->id,
            'relation_type' => 'related', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->actingAs($member)->getJson("/files/{$visible->id}/related-graph");
        $response->assertOk();

        $this->assertSame([$visible->id], array_column($response->json('nodes'), 'id'));
        $this->assertSame([], $response->json('edges'));
    }

    public function test_the_broken_source_report_says_whether_anything_still_works(): void
    {
        $this->setUpPortal();
        $admin = $this->admin();

        $rescuable = $this->asset();
        $this->primaryOf($rescuable)->update(['status' => 'broken']);
        MediaSource::create(['media_file_id' => $rescuable->id, 'type' => 'nas', 'locator' => 'b.mp4', 'is_primary' => false, 'is_enabled' => true, 'status' => 'healthy']);

        $lost = $this->asset();
        $this->primaryOf($lost)->update(['status' => 'broken']);

        $response = $this->actingAs($admin)->getJson('/sources/broken');
        $response->assertOk();

        $byId = collect($response->json('assets'))->keyBy('id');
        $this->assertTrue($byId[$rescuable->id]['has_working_source']);
        $this->assertFalse($byId[$lost->id]['has_working_source']);
    }
}
