<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\McpAccessToken;
use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\MediaAccessService;
use App\Services\RecycleRetentionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The 8 December 2026 retest of the deployed v20.00 portal.
 *
 * Forty-four findings; these are the six that were defects in this codebase
 * rather than configuration, missing evidence or work nobody has started.
 * Each test is named for the finding it closes.
 */
class DecemberReviewTest extends TestCase
{
    use RefreshDatabase;

    private function department(string $name = 'Multimedia'): Department
    {
        return Department::firstOrCreate(['name' => $name], ['is_active' => true, 'is_system' => false]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => 'super-admin', 'department_id' => null, 'status' => 'active']);
    }

    private function operator(): User
    {
        return User::factory()->create([
            'role' => 'department-operator', 'department_id' => $this->department()->id, 'status' => 'active',
        ]);
    }

    private function folder(string $name, ?MediaFolder $parent = null): MediaFolder
    {
        return MediaFolder::create([
            'department_id' => $this->department()->id,
            'parent_id' => $parent?->id,
            'name' => $name,
            'is_active' => true,
            'created_by' => User::query()->value('id'),
        ]);
    }

    private function asset(array $overrides = []): MediaFile
    {
        return MediaFile::create(array_replace([
            'name' => 'Poster.png', 'type' => 'image', 'size' => 12,
            'department_id' => $this->department()->id,
            'asset_status' => 'active', 'access_policy' => 'public',
            'file_path' => 'uploads/images/poster.png', 'tags' => [],
        ], $overrides));
    }

    private function rpc(string $token, string $tool, array $arguments = [])
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], ['Authorization' => 'Bearer '.$token]);
    }

    // ------------------------------------------------- F32 trash retention

    /**
     * The bin kept everything for ever, because retention_days shipped as 0.
     * The extension asks for thirty days, and Management has approved it.
     */
    public function test_f32_the_recycle_bin_keeps_items_for_thirty_days_by_default(): void
    {
        $this->assertSame(30, RecycleRetentionService::DEFAULT_DAYS);
        $this->assertSame(30, RecycleRetentionService::defaults()['retention_days']);

        // The migration has run, so a fresh installation already carries it.
        $this->assertSame(30, (int) SystemSetting::valueFor('recycle.retention', [])['retention_days']);
    }

    /** An item purges only once it has been in the bin longer than that. */
    public function test_f32_only_items_past_the_retention_period_are_purged(): void
    {
        $recent = $this->asset(['name' => 'Yesterday.png']);
        $recent->delete();

        $old = $this->asset(['name' => 'LongGone.png', 'file_path' => 'uploads/images/old.png']);
        $old->delete();
        $old->forceFill(['deleted_at' => now()->subDays(31)])->saveQuietly();

        $result = app(RecycleRetentionService::class)->run();

        $this->assertTrue($result['enabled'], 'Retention is on by default now.');
        $this->assertSame(1, $result['purged']);
        $this->assertNotNull(MediaFile::onlyTrashed()->find($recent->id), 'An item deleted yesterday must stay.');
        $this->assertNull(MediaFile::withTrashed()->find($old->id));
    }

    /**
     * And an administrator can still switch it off entirely, which is what
     * the organisation-control half of the requirement means.
     */
    public function test_f32_an_administrator_can_switch_automatic_purging_off(): void
    {
        $old = $this->asset(['name' => 'Kept.png']);
        $old->delete();
        $old->forceFill(['deleted_at' => now()->subDays(400)])->saveQuietly();

        $this->actingAs($this->superAdmin())
            ->patchJson('/settings/feature-completion', [
                'section' => 'recycle_retention',
                'settings' => ['retention_days' => 0, 'max_per_run' => 250],
            ]);

        // The screen posts a form, so success is a redirect back; what matters
        // is that the stored policy actually changed.
        $this->assertSame(0, (int) SystemSetting::valueFor('recycle.retention', [])['retention_days']);
        $this->assertFalse(app(RecycleRetentionService::class)->run()['enabled']);
        $this->assertNotNull(MediaFile::onlyTrashed()->find($old->id), 'Nothing may be purged while it is off.');
    }

    // ------------------------------------------------------- F41 the name

    /**
     * The login page called itself one thing and the header another, because
     * the title read APP_NAME while everything else read the branding
     * setting. There is one fallback now, and no file writes it out again.
     */
    public function test_f41_one_place_decides_what_the_product_is_called(): void
    {
        $this->assertSame('Asset Library', config('branding.product_name'));
        $this->assertSame('SMVS Asset Library', config('branding.portal_name'));

        $offenders = [];
        foreach ([base_path('app'), base_path('resources/js'), base_path('config'), base_path('routes')] as $root) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
            foreach ($files as $file) {
                if (!$file->isFile()) continue;
                if (!preg_match('/\.(php|tsx?|css)$/', $file->getFilename())) continue;
                if ($file->getFilename() === 'branding.php') continue; // where the history is explained
                $source = (string) file_get_contents($file->getPathname());
                if (str_contains($source, 'Karyalay Portal') || str_contains($source, 'SMVS Storage')) {
                    $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders, 'The old product name is back in the source.');
    }

    /** What the browser tab says and what the header says are now the same value. */
    public function test_f41_the_browser_title_follows_the_portal_name(): void
    {
        SystemSetting::put('branding.settings', ['portal_name' => 'Translation - Asset Library']);

        $response = $this->actingAs($this->superAdmin())->get('/')->assertSuccessful();

        $response->assertSee('<title inertia>Translation - Asset Library</title>', false);
    }

    // ------------------------------------- F14 the tray over the Bulk Edit

    /**
     * At 854x690 the completed upload tray sat over the Bulk Edit footer and
     * swallowed the Apply click; collapsing it did not help, only closing it.
     * The tray is ambient status, so it belongs under anything modal.
     */
    public function test_f14_the_transfer_tray_sits_below_anything_modal(): void
    {
        $css = (string) file_get_contents(base_path('resources/css/app.css'));

        $layer = function (string $selector) use ($css): int {
            $this->assertMatchesRegularExpression('/\\'.$selector.'\{[^}]*z-index:(\d+)/', $css, $selector.' has no z-index.');
            preg_match('/\\'.$selector.'\{[^}]*z-index:(\d+)/', $css, $m);
            return (int) $m[1];
        };

        $tray = $layer('.exp-tray');
        $this->assertLessThan($layer('.modal-overlay'), $tray, 'The tray must not cover a dialog.');
        $this->assertLessThan($layer('.image-zoom-overlay'), $tray);
        $this->assertGreaterThan(100, $tray, 'It still has to float above the page.');
    }

    // ------------------------------------------- F24 where the asset lives

    /**
     * Found through search, an asset gave no clue which folder it was in.
     * File Details now gets the full path and the folder to open.
     */
    public function test_f24_an_asset_carries_the_folder_it_lives_in(): void
    {
        $parent = $this->folder('Projects');
        $child = $this->folder('Annakut 2026', $parent);
        $file = $this->asset(['folder_id' => $child->id]);

        $payload = app(MediaAccessService::class)->presentation($file->fresh(), $this->superAdmin());

        $this->assertSame($child->id, $payload['folder_id']);
        $this->assertSame('Projects / Annakut 2026', $payload['folder_path']);
    }

    /** An asset at the root says so rather than inventing a path. */
    public function test_f24_an_asset_outside_any_folder_reports_no_path(): void
    {
        $payload = app(MediaAccessService::class)
            ->presentation($this->asset()->fresh(), $this->superAdmin());

        $this->assertNull($payload['folder_id']);
        $this->assertNull($payload['folder_path']);
    }

    // ------------------------------------------------ F06 search, the same

    /**
     * A tag query found the assets in Browse and nothing at all through MCP,
     * because the agent's search matched only name and description.
     */
    public function test_f06_an_agent_finds_an_asset_by_its_tag(): void
    {
        $this->asset(['name' => 'DSC_0199.jpg', 'tags' => ['Annakut']]);
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'search_files', ['query' => 'Annakut'])
            ->assertSuccessful()->json('result');

        $this->assertFalse($result['isError'] ?? true, 'The call itself must succeed.');
        $this->assertSame(1, $result['structuredContent']['count'], 'A tag query must reach the agent too.');
        $this->assertSame('DSC_0199.jpg', $result['structuredContent']['files'][0]['name']);
    }

    /** And the administrator's Gujarati aliases apply there as well. */
    public function test_f06_an_agent_finds_an_asset_through_a_configured_alias(): void
    {
        SystemSetting::put('search.settings', [
            'aliases' => true,
            'alias_groups' => [['Annakut', 'અન્નકૂટ', 'अन्नकूट']],
        ]);

        $this->asset(['name' => 'DSC_0199.jpg', 'tags' => ['Annakut']]);
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'search_files', ['query' => 'અન્નકૂટ'])
            ->assertSuccessful()->json('result');

        $this->assertSame(1, $result['structuredContent']['count'],
            'A configured alias must behave the same through an agent as in Browse.');
    }

    /** A term with a LIKE wildcard in it is a term, not a pattern. */
    public function test_f06_a_wildcard_in_the_query_matches_nothing_by_itself(): void
    {
        $this->asset(['name' => 'Poster.png']);
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'search_files', ['query' => '%'])
            ->assertSuccessful()->json('result');

        $this->assertSame(0, $result['structuredContent']['count']);
    }

    // ----------------------------------------------- F21 the PDF, in place

    /**
     * The PDF endpoint always returned a real PDF; the modal showed a document
     * icon and a link out. The pane renders it now, with the link kept as the
     * fallback for a browser that cannot.
     */
    public function test_f21_a_pdf_is_rendered_in_the_pane(): void
    {
        $source = (string) file_get_contents(base_path('resources/js/Components/modals/PreviewModal.tsx'));

        $this->assertStringContainsString('type="application/pdf"', $source,
            'A PDF must render inline, not as an icon and a link.');
        $this->assertStringContainsString('pdf-inline-fallback', $source,
            'The link out stays, for a browser with no PDF viewer.');

        $this->assertStringContainsString('.pdf-inline-viewer',
            (string) file_get_contents(base_path('resources/css/app.css')));
    }

    // ------------------------------------ F22 the name says which version

    /**
     * Restoring version 1 produced a version 3 still called "_V1", so the
     * library, the download and an agent all disagreed with the portal.
     */
    public function test_f22_a_restored_file_is_named_for_the_version_it_becomes(): void
    {
        $rule = fn (string $name, int $v) => \App\Services\MediaVersionService::nameForVersion($name, $v);

        $this->assertSame('2026_T4821_Annakut_V3.jpg', $rule('2026_T4821_Annakut_V1.jpg', 3));
        $this->assertSame('2026_T4821_Annakut_V5.JPG', $rule('2026_T4821_Annakut_v2.JPG', 5));
        $this->assertSame('Annakut_V13.jpg', $rule('Annakut_V12.jpg', 13));
    }

    /** A name that does not follow the convention is left exactly as it is. */
    public function test_f22_a_name_without_the_convention_is_not_invented_into_one(): void
    {
        foreach (['Poster.png', 'Annakut 2026.jpg', 'V1.png', 'report_v.pdf'] as $name) {
            $this->assertSame($name, \App\Services\MediaVersionService::nameForVersion($name, 7), $name);
        }
    }

    // --------------------------------------- F44 what an agent can finish

    private function departmentAdmin(): User
    {
        return User::factory()->create([
            'role' => 'department-admin', 'department_id' => $this->department()->id, 'status' => 'active',
        ]);
    }

    /**
     * MCP uploads land as drafts and the contract had no way to activate one,
     * so an agent could not complete Upload -> Describe -> Publish.
     */
    public function test_f44_an_agent_can_publish_a_draft_it_has_described(): void
    {
        SystemSetting::put('metadata.settings', ['required_fields' => []]);
        $file = $this->asset(['asset_status' => 'draft']);
        $token = McpAccessToken::issue($this->departmentAdmin(), 'Test client')['plain'];

        $result = $this->rpc($token, 'publish_files', [
            'file_ids' => [$file->id], 'asset_status' => 'active',
        ])->assertSuccessful()->json('result');

        $this->assertFalse($result['isError'] ?? true, $result['content'][0]['text'] ?? '');
        $this->assertSame([], $result['structuredContent']['skipped']);
        $this->assertSame('active', $file->fresh()->asset_status);
    }

    /** And it is refused the same way the folder screen refuses it. */
    public function test_f44_publishing_still_requires_the_metadata_the_portal_requires(): void
    {
        SystemSetting::put('metadata.settings', ['required_fields' => ['year', 'event_id']]);
        $file = $this->asset(['asset_status' => 'draft', 'year' => null, 'event_id' => null]);
        $token = McpAccessToken::issue($this->departmentAdmin(), 'Test client')['plain'];

        $result = $this->rpc($token, 'publish_files', [
            'file_ids' => [$file->id], 'asset_status' => 'active',
        ])->assertSuccessful()->json('result');

        $this->assertSame('draft', $file->fresh()->asset_status, 'An incomplete asset must not go live.');
        // The same human labels the folder screen reports, not field keys.
        $skipped = $result['structuredContent']['skipped'];
        $this->assertCount(1, $skipped);
        $this->assertCount(2, $skipped[0]['missing']);
        $this->assertStringContainsStringIgnoringCase('year', implode(', ', $skipped[0]['missing']));
    }

    /** An operator may describe an asset but may not publish it. */
    public function test_f44_publishing_is_refused_to_an_operator(): void
    {
        $file = $this->asset(['asset_status' => 'draft']);
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'publish_files', [
            'file_ids' => [$file->id], 'asset_status' => 'active',
        ])->assertSuccessful()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('draft', $file->fresh()->asset_status);
    }

    /** The bin is reachable, and it is a soft delete both ways. */
    public function test_f44_an_agent_can_trash_and_restore_an_asset(): void
    {
        $file = $this->asset();
        $token = McpAccessToken::issue($this->departmentAdmin(), 'Test client')['plain'];

        $this->rpc($token, 'trash_files', ['file_ids' => [$file->id]])->assertSuccessful();
        $this->assertSoftDeleted('media_files', ['id' => $file->id]);

        $this->rpc($token, 'restore_files', ['file_ids' => [$file->id]])->assertSuccessful();
        $restored = MediaFile::find($file->id);
        $this->assertNotNull($restored, 'The same asset must come back, with its own id.');
        $this->assertSame($file->name, $restored->name);
    }

    /** Nothing exposed over MCP can purge permanently. */
    public function test_f44_no_tool_purges_anything_for_good(): void
    {
        $names = array_column(\App\Mcp\ToolRegistry::tools(), 'name');

        foreach (['purge', 'force_delete', 'destroy_file', 'empty_bin'] as $forbidden) {
            $this->assertNotContains($forbidden, $names);
        }
        $this->assertStringNotContainsString('forceDelete',
            (string) file_get_contents(base_path('app/Mcp/PortalTools.php')));
    }

    /** An agent can find out which workspaces it may work in. */
    public function test_f44_an_agent_can_discover_its_workspaces(): void
    {
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'list_departments')->assertSuccessful()->json('result');

        $departments = $result['structuredContent']['departments'];
        $this->assertCount(1, $departments, 'An operator sees only their own.');
        $this->assertTrue($departments[0]['is_own']);
    }

    // ------------------------------------------- F07 the published contract

    /**
     * Discovery has always declared which arguments a tool requires. Nothing
     * checked, so a missing file_id reached PHP and came back as
     * `Undefined array key "file_id"`.
     */
    public function test_f07_a_tool_called_without_a_required_argument_is_refused_cleanly(): void
    {
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'get_file', [])->assertSuccessful()->json('result');

        $this->assertTrue($result['isError']);
        $message = $result['content'][0]['text'];
        $this->assertStringContainsString('file_id', $message);
        $this->assertStringNotContainsString('Undefined array key', $message,
            'A client must not be shown the internals.');
    }

    /** An empty value is as missing as no value at all. */
    public function test_f07_an_empty_required_argument_counts_as_missing(): void
    {
        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        $result = $this->rpc($token, 'create_folder', ['name' => ''])->assertSuccessful()->json('result');

        $this->assertTrue($result['isError']);
    }

    /** Every tool that declares required arguments is covered by the check. */
    public function test_f07_the_check_reads_the_contract_that_discovery_publishes(): void
    {
        $withRequirements = collect(\App\Mcp\ToolRegistry::tools())
            ->filter(fn ($tool) => ($tool['schema']['required'] ?? []) !== []);

        $this->assertGreaterThan(5, $withRequirements->count(),
            'If this drops, the registry shape changed and the guard may be reading nothing.');

        $token = McpAccessToken::issue($this->operator(), 'Test client')['plain'];

        foreach ($withRequirements as $tool) {
            $result = $this->rpc($token, $tool['name'], [])->assertSuccessful()->json('result');
            $this->assertTrue($result['isError'] ?? false, $tool['name'].' accepted a call with no arguments.');
            $this->assertStringNotContainsString('Undefined array key', $result['content'][0]['text'],
                $tool['name'].' leaked an internal warning.');
        }
    }
}
