<?php

namespace App\Http\Controllers;

use App\Models\IntegrationConnection;
use App\Models\IntegrationScope;
use App\Services\AuditService;
use App\Services\GoogleDriveFolderClient;
use App\Services\RemoteFolderClient;
use App\Services\ScopeIndexService;
use Illuminate\Http\Request;

/**
 * Approved connector scopes: adding one, indexing it, taking it away (F27).
 *
 * Approving a folder on somebody else's Drive is an administrative decision
 * with a blast radius, so it is a Super Admin action and every step of it is
 * audited - the approval, each indexing run and the removal.
 */
class IntegrationScopeController extends Controller
{
    public function __construct(private ScopeIndexService $scopes) {}

    public function index(Request $request)
    {
        $this->assertAdmin($request);

        return response()->json([
            'scopes' => IntegrationScope::query()->with('connection:id,name,type,is_active')->orderBy('name')->get()
                ->map(fn (IntegrationScope $scope) => $this->payload($scope))->all(),
            'connections' => IntegrationConnection::query()
                ->whereIn('type', ['google-drive', 'nas'])
                ->orderBy('name')->get(['id', 'name', 'type', 'is_active']),
            'search_enabled' => $this->scopes->searchEnabled(),
        ]);
    }

    public function store(Request $request, AuditService $audit)
    {
        $this->assertAdmin($request);

        $data = $request->validate([
            'integration_connection_id' => 'required|integer|exists:integration_connections,id',
            'remote_id' => 'required|string|max:255',
            'name' => 'nullable|string|max:255',
            'path' => 'nullable|string|max:1000',
            'include_in_search' => 'sometimes|boolean',
        ]);

        $connection = IntegrationConnection::findOrFail($data['integration_connection_id']);
        abort_unless(in_array($connection->type, ['google-drive', 'nas'], true), 422, __('messages.scope.wrong_type'));

        $name = ($data['name'] ?? null)
            ?: $this->client($connection)->folderName($connection, $data['remote_id'])
            ?: $data['remote_id'];

        $scope = IntegrationScope::updateOrCreate(
            ['integration_connection_id' => $connection->id, 'remote_id' => $data['remote_id']],
            [
                'name' => $name,
                'path' => ($data['path'] ?? null) ?: $name,
                // Default on, as the extension asks.
                'include_in_search' => $request->boolean('include_in_search', true),
                'is_active' => true,
                'created_by' => $request->user()->id,
            ],
        );

        $audit->log($request, 'integration.scope.approved', $connection, 'Connector scope approved.', [
            'scope_id' => (int) $scope->id, 'remote_id' => $scope->remote_id, 'name' => $scope->name,
        ]);

        return response()->json(['scope' => $this->payload($scope), 'message' => __('messages.scope.approved')], 201);
    }

    public function update(Request $request, IntegrationScope $integrationScope, AuditService $audit)
    {
        $this->assertAdmin($request);

        $data = $request->validate([
            'include_in_search' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
            'name' => 'sometimes|string|max:255',
        ]);

        $integrationScope->update($data);
        $audit->log($request, 'integration.scope.updated', $integrationScope->connection, 'Connector scope updated.', [
            'scope_id' => (int) $integrationScope->id,
            'include_in_search' => (bool) $integrationScope->include_in_search,
            'is_active' => (bool) $integrationScope->is_active,
        ]);

        return response()->json(['scope' => $this->payload($integrationScope->fresh()), 'message' => __('messages.scope.updated')]);
    }

    /**
     * Withdraw an approval.
     *
     * The index goes with it, by cascade. There is nothing else to clean up,
     * because the portal never held the bytes - which is the point of a
     * reference-only connector and what makes withdrawal one action.
     */
    public function destroy(Request $request, IntegrationScope $integrationScope, AuditService $audit)
    {
        $this->assertAdmin($request);

        $audit->log($request, 'integration.scope.removed', $integrationScope->connection, 'Connector scope removed.', [
            'scope_id' => (int) $integrationScope->id, 'name' => $integrationScope->name,
            'items_removed' => (int) $integrationScope->item_count,
        ]);
        $integrationScope->delete();

        return response()->json(['deleted' => true, 'message' => __('messages.scope.removed')]);
    }

    /** Walk the approved folder and refresh what the portal knows of it. */
    public function reindex(Request $request, IntegrationScope $integrationScope, AuditService $audit)
    {
        $this->assertAdmin($request);
        abort_unless($integrationScope->connection?->is_active, 422, __('messages.scope.connection_off'));

        $result = $this->scopes->index($integrationScope, $this->client($integrationScope->connection));

        $audit->log($request, 'integration.scope.indexed', $integrationScope->connection, 'Connector scope indexed.', [
            'scope_id' => (int) $integrationScope->id,
        ] + $result);

        return response()->json($result + ['scope' => $this->payload($integrationScope->fresh())]);
    }

    /** Walk one level of an indexed scope, for the browse pane. */
    public function browse(Request $request, IntegrationScope $integrationScope)
    {
        // Browsing uses the index, so the same three gates that govern search
        // govern this: a scope nobody may search is not a back door.
        abort_unless(
            in_array((int) $integrationScope->id, $this->scopes->searchableScopeIds($request->user()), true)
            || $request->user()->role === 'super-admin',
            403,
        );

        return response()->json([
            'items' => $this->scopes->browse($integrationScope, $request->input('parent')),
            'scope' => ['id' => (int) $integrationScope->id, 'name' => $integrationScope->name],
        ]);
    }

    // --------------------------------------------------------------- bits

    private function client(IntegrationConnection $connection): RemoteFolderClient
    {
        // Bound in the container so a test can answer from an array, and so
        // a second connector type is a binding rather than a branch here.
        return app(RemoteFolderClient::class);
    }

    private function assertAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'super-admin', 403);
    }

    private function payload(IntegrationScope $scope): array
    {
        return [
            'id' => (int) $scope->id,
            'connection_id' => (int) $scope->integration_connection_id,
            'connection' => $scope->connection?->name,
            'type' => $scope->connection?->type,
            'remote_id' => $scope->remote_id,
            'name' => $scope->name,
            'path' => $scope->path,
            'include_in_search' => (bool) $scope->include_in_search,
            'is_active' => (bool) $scope->is_active,
            'item_count' => (int) $scope->item_count,
            'last_indexed_at' => $scope->last_indexed_at?->toIso8601String(),
            'last_error' => $scope->last_error,
        ];
    }
}
