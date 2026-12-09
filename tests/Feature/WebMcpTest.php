<?php

namespace Tests\Feature;

use App\Mcp\ToolRegistry;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\MediaFolder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The WebMCP bridge (F40).
 *
 * The review asked for a registration contract and permission-preserving
 * invocation. The contract is tested for being the same inventory the token
 * endpoint publishes - one source, so the two front doors cannot drift - and
 * the invocation is tested at the only place it matters: a person who may
 * not do something still may not do it through an agent.
 */
class WebMcpTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private function setUpPortal(): void
    {
        $this->department = Department::create(['name' => 'Multimedia', 'is_active' => true]);
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.uniqid().'@example.test',
            'password' => bcrypt('secret'), 'role' => $role,
            'department_id' => $this->department->id, 'is_active' => true, 'status' => 'active',
        ]);
    }

    public function test_the_contract_is_not_offered_to_a_stranger(): void
    {
        $this->setUpPortal();

        $this->getJson('/webmcp/contract')->assertStatus(401);
        $this->postJson('/webmcp/call', ['name' => 'list_departments'])->assertStatus(401);
    }

    public function test_the_contract_publishes_every_tool_with_its_schema(): void
    {
        $this->setUpPortal();

        $response = $this->actingAs($this->user('super-admin'))->getJson('/webmcp/contract');
        $response->assertOk();

        // The same inventory the token endpoint publishes, from the same
        // registry - two front doors, one list.
        $this->assertCount(count(ToolRegistry::tools()), $response->json('tools'));
        $this->assertSame(array_column(ToolRegistry::tools(), 'name'), array_column($response->json('tools'), 'name'));

        $search = collect($response->json('tools'))->firstWhere('name', 'search_files');
        $this->assertSame('object', $search['inputSchema']['type']);
        $this->assertTrue($search['annotations']['readOnlyHint']);
    }

    public function test_the_contract_says_whose_authority_it_is_borrowing(): void
    {
        $this->setUpPortal();
        $user = $this->user('department-operator');

        $response = $this->actingAs($user)->getJson('/webmcp/contract');

        $this->assertSame('session', $response->json('bridge.authority'));
        $this->assertSame($user->name, $response->json('bridge.acting_as.name'));
        $this->assertSame('department-operator', $response->json('bridge.acting_as.role'));
        $this->assertSame('Multimedia', $response->json('bridge.acting_as.department'));
        $this->assertContains('delete_folder', $response->json('bridge.destructive_tools'));
    }

    public function test_a_tool_runs_as_the_signed_in_person(): void
    {
        $this->setUpPortal();

        $response = $this->actingAs($this->user('super-admin'))
            ->postJson('/webmcp/call', ['name' => 'list_departments', 'arguments' => []]);

        $response->assertOk();
        $this->assertFalse($response->json('isError'));
        $this->assertSame('Multimedia', $response->json('structuredContent.departments.0.name'));
    }

    /**
     * The whole point of the bridge: it adds no authority.
     *
     * A Member cannot create a folder by clicking, and cannot create one
     * through an agent either - and the refusal is the same refusal, not a
     * different code path that happens to also say no.
     */
    public function test_an_agent_cannot_do_what_the_person_cannot_do(): void
    {
        $this->setUpPortal();

        $response = $this->actingAs($this->user('member'))
            ->postJson('/webmcp/call', ['name' => 'create_folder', 'arguments' => ['name' => 'Mine']]);

        $response->assertOk();
        $this->assertTrue($response->json('isError'));
        $this->assertSame(0, MediaFolder::count());
    }

    public function test_the_same_tool_works_for_someone_who_may_use_it(): void
    {
        $this->setUpPortal();

        $response = $this->actingAs($this->user('department-admin'))
            ->postJson('/webmcp/call', ['name' => 'create_folder', 'arguments' => ['name' => '2026_Shibir_Multimedia_AZ-3']]);

        $response->assertOk();
        $this->assertFalse($response->json('isError'));
        $this->assertSame(1, MediaFolder::count());
    }

    public function test_a_missing_required_argument_is_a_readable_refusal(): void
    {
        $this->setUpPortal();

        $response = $this->actingAs($this->user('super-admin'))
            ->postJson('/webmcp/call', ['name' => 'get_file', 'arguments' => []]);

        $response->assertOk();
        $this->assertTrue($response->json('isError'));
        $this->assertStringContainsString('file_id', $response->json('content.0.text'));
    }

    public function test_an_unknown_tool_is_refused_rather_than_crashing(): void
    {
        $this->setUpPortal();

        $response = $this->actingAs($this->user('super-admin'))
            ->postJson('/webmcp/call', ['name' => 'drop_everything']);

        $response->assertStatus(404);
        $this->assertTrue($response->json('isError'));
    }

    public function test_an_agent_call_is_recorded_as_one(): void
    {
        $this->setUpPortal();
        $user = $this->user('super-admin');

        $this->actingAs($user)->postJson('/webmcp/call', [
            'name' => 'list_departments', 'arguments' => [], 'client' => 'Test harness',
        ])->assertOk();

        $entry = AuditLog::where('event', 'webmcp.tool.called')->latest('id')->firstOrFail();
        $context = is_array($entry->context) ? $entry->context : json_decode((string) $entry->context, true);

        $this->assertSame('list_departments', $context['tool']);
        $this->assertFalse($context['refused']);
        $this->assertSame('Test harness', $context['client']);
    }

    public function test_a_refused_call_is_recorded_as_refused(): void
    {
        $this->setUpPortal();

        $this->actingAs($this->user('member'))
            ->postJson('/webmcp/call', ['name' => 'create_folder', 'arguments' => ['name' => 'Mine']])
            ->assertOk();

        $entry = AuditLog::where('event', 'webmcp.tool.called')->latest('id')->firstOrFail();
        $context = is_array($entry->context) ? $entry->context : json_decode((string) $entry->context, true);

        $this->assertTrue($context['refused']);
        $this->assertTrue($context['writes']);
    }

    /** The in-page bundle must actually register, or none of this is reachable. */
    public function test_the_bundle_registers_the_model_context(): void
    {
        $source = file_get_contents(base_path('resources/js/webmcp.ts'));

        $this->assertStringContainsString('navigator.modelContext', $source);
        $this->assertStringContainsString('registerTool', $source);
        $this->assertStringContainsString('asset-library-webmcp', $source);
        // And the entry point has to call it.
        $this->assertStringContainsString('registerWebMcp', file_get_contents(base_path('resources/js/app.tsx')));
    }
}
