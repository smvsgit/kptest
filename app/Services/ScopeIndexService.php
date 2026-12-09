<?php

namespace App\Services;

use App\Models\IntegrationScope;
use App\Models\IntegrationScopeItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Walking an approved scope, and searching what it found (F27).
 *
 * The review asked for recursive indexing of an approved path, a default-on
 * "include in search" control, combined authorised results, scope removal and
 * access enforcement - and said in so many words that a whole-account crawl
 * or a handful of individual reference records would not do.
 *
 * So the walk starts at the scope root and never climbs above it. Children
 * are asked for one folder at a time, which is the only operation a connector
 * client has to implement; everything else here - the caps, the pruning, the
 * search, the enforcement - is the same whatever is on the other end.
 *
 * Three caps, because an approved folder can still be enormous and an
 * indexing run that never finishes is its own kind of outage.
 */
class ScopeIndexService
{
    public const MAX_DEPTH = 10;

    public const MAX_ITEMS = 20000;

    public function __construct(private WorkspaceService $workspaces) {}

    /**
     * Walk a scope and write what is in it.
     *
     * Anything that has gone from the remote folder is removed from the index
     * in the same pass, so a file deleted at the far end stops being findable
     * here rather than lingering as a result that leads nowhere.
     *
     * @return array{indexed:int,removed:int,depth:int,truncated:bool,error:?string}
     */
    public function index(IntegrationScope $scope, RemoteFolderClient $client): array
    {
        $connection = $scope->connection;
        if (!$connection) return ['indexed' => 0, 'removed' => 0, 'depth' => 0, 'truncated' => false, 'error' => 'No connection.'];

        $seen = [];
        $indexed = 0;
        $deepest = 0;
        $truncated = false;
        $error = null;

        // Breadth-first, so a cap cuts the deepest level rather than one
        // arbitrary branch, and a wide shallow folder is fully indexed.
        $frontier = [['id' => (string) $scope->remote_id, 'path' => (string) ($scope->path ?: $scope->name)]];

        try {
            for ($depth = 1; $depth <= self::MAX_DEPTH && $frontier && !$truncated; $depth++) {
                $next = [];

                foreach ($frontier as $folder) {
                    foreach ($client->children($connection, $folder['id']) as $child) {
                        if ($indexed >= self::MAX_ITEMS) { $truncated = true; break 2; }

                        $remoteId = (string) ($child['remote_id'] ?? '');
                        if ($remoteId === '') continue;

                        $path = rtrim($folder['path'], '/').'/'.($child['name'] ?? '');

                        IntegrationScopeItem::updateOrCreate(
                            ['integration_scope_id' => $scope->id, 'remote_id' => $remoteId],
                            [
                                'parent_remote_id' => $folder['id'],
                                'name' => (string) ($child['name'] ?? ''),
                                'path' => $path,
                                'mime_type' => $child['mime_type'] ?? null,
                                'is_folder' => (bool) ($child['is_folder'] ?? false),
                                'size' => $child['size'] ?? null,
                                'web_url' => $child['web_url'] ?? null,
                                'modified_at' => $child['modified_at'] ?? null,
                                'indexed_at' => now(),
                            ],
                        );

                        $seen[] = $remoteId;
                        $indexed++;
                        $deepest = max($deepest, $depth);

                        if ($child['is_folder'] ?? false) $next[] = ['id' => $remoteId, 'path' => $path];
                    }
                }

                $frontier = $next;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        // Only prune on a clean run. A connector that failed half way through
        // has not told us anything about what is still there, and deleting
        // the rest of the index on that basis would be wrong.
        $removed = 0;
        if (!$error && !$truncated) {
            $removed = IntegrationScopeItem::where('integration_scope_id', $scope->id)
                ->when($seen, fn ($q) => $q->whereNotIn('remote_id', $seen))
                ->delete();
        }

        $scope->update([
            'item_count' => IntegrationScopeItem::where('integration_scope_id', $scope->id)->count(),
            'last_indexed_at' => now(),
            'last_error' => $error,
        ]);

        return ['indexed' => $indexed, 'removed' => $removed, 'depth' => $deepest, 'truncated' => $truncated, 'error' => $error];
    }

    // ------------------------------------------------------------- search

    /** Is the portal set to include connector results in search at all? */
    public function searchEnabled(): bool
    {
        $settings = \App\Models\SystemSetting::valueFor('search.settings', []);

        // Default on, as the extension asks. An administrator can turn it off.
        return (bool) ($settings['include_connectors'] ?? true);
    }

    /**
     * The scopes a person's search may reach.
     *
     * Three gates, all of which have to agree: the scope is switched on and
     * marked for search, the portal has connector search enabled, and the
     * person's workspace is allowed to use that connector. Removing a scope
     * removes its items by cascade, so there is no fourth gate to forget.
     */
    public function searchableScopeIds(User $user): array
    {
        if (!$this->searchEnabled()) return [];

        $departmentId = $user->department_id ? (int) $user->department_id : null;

        return IntegrationScope::searchable()
            ->whereHas('connection', fn (Builder $q) => $q->where('is_active', true))
            ->get(['id', 'integration_connection_id'])
            ->filter(fn (IntegrationScope $scope) => $this->workspaces->allowsConnector($departmentId, (int) $scope->integration_connection_id))
            ->pluck('id')->map('intval')->values()->all();
    }

    /**
     * Matching entries from every scope this person may search.
     *
     * Folders are left out: someone searching the library is looking for
     * something to open, and a folder name that happens to contain the word
     * is noise between them and it.
     *
     * @return array<int,array<string,mixed>>
     */
    public function search(User $user, string $term, int $limit = 25): array
    {
        $term = trim($term);
        if ($term === '') return [];

        $scopeIds = $this->searchableScopeIds($user);
        if (!$scopeIds) return [];

        $escaped = addcslashes($term, '%_\\');

        return IntegrationScopeItem::query()
            ->whereIn('integration_scope_id', $scopeIds)
            ->where('is_folder', false)
            ->where('name', 'like', '%'.$escaped.'%')
            ->with('scope:id,name,integration_connection_id')
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (IntegrationScopeItem $item) => [
                'remote_id' => $item->remote_id,
                'name' => $item->name,
                'path' => $item->path,
                'mime_type' => $item->mime_type,
                'size' => $item->size ? (int) $item->size : null,
                'open_url' => $item->web_url,
                'scope' => $item->scope?->name,
                'scope_id' => (int) $item->integration_scope_id,
                'modified_at' => $item->modified_at?->toIso8601String(),
                // So a combined result list can say where a row came from
                // rather than mixing library assets and references silently.
                'source' => 'connector',
            ])
            ->values()->all();
    }

    /** Browse one scope, one folder at a time, from the index. */
    public function browse(IntegrationScope $scope, ?string $parentRemoteId = null): array
    {
        return IntegrationScopeItem::query()
            ->where('integration_scope_id', $scope->id)
            ->where('parent_remote_id', $parentRemoteId ?: $scope->remote_id)
            ->orderByDesc('is_folder')->orderBy('name')
            ->limit(500)->get()
            ->map(fn (IntegrationScopeItem $item) => [
                'remote_id' => $item->remote_id,
                'name' => $item->name,
                'is_folder' => (bool) $item->is_folder,
                'mime_type' => $item->mime_type,
                'size' => $item->size ? (int) $item->size : null,
                'open_url' => $item->web_url,
                'path' => $item->path,
            ])->values()->all();
    }
}
