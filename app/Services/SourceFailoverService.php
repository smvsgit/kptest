<?php

namespace App\Services;

use App\Models\MediaFile;
use App\Models\MediaSource;
use Illuminate\Support\Facades\DB;

/**
 * Multi-source identity, and what to do when one of them breaks (F43).
 *
 * An asset can be in more than one place: the primary copy on the portal's
 * own storage, the same thing on the NAS, a reference to the Drive original,
 * a YouTube publication. They are one asset with several sources, which is
 * what the review meant by multi-source identity.
 *
 * The useful consequence is that a broken source need not be a broken asset.
 * If the NAS reference has gone stale, the Drive reference may be fine, and
 * the person trying to open it does not care which one answered.
 *
 * The order is deliberate and not configurable: primary first, then healthy,
 * then unchecked, then broken. An unchecked source is tried before a broken
 * one because "we have never looked" and "we looked and it was gone" are
 * different, and only one of them is evidence.
 */
class SourceFailoverService
{
    private const HEALTH_ORDER = ['healthy' => 0, 'active' => 1, 'unknown' => 2, 'degraded' => 3, 'broken' => 4, 'inactive' => 5];

    /**
     * The sources to try, best first.
     *
     * @return \Illuminate\Support\Collection<int,MediaSource>
     */
    public function order(MediaFile $media): \Illuminate\Support\Collection
    {
        // One composite key rather than three comparisons, so the order is
        // readable in one line: primary, then health, then oldest first.
        return $media->sources()->where('is_enabled', true)->get()
            ->sortBy(fn (MediaSource $source) => sprintf(
                '%d%d%010d',
                $source->is_primary ? 0 : 1,
                $this->rank($source),
                (int) $source->id,
            ))
            ->values();
    }

    private function rank(MediaSource $source): int
    {
        return self::HEALTH_ORDER[$source->status] ?? 3;
    }

    /**
     * The source a request should actually be served from.
     *
     * The primary is used when it is not known to be broken. When it is, the
     * best alternative is used instead - and the fact that a fallback was
     * needed travels back to the caller, so the audit entry can say so rather
     * than making a quietly degraded delivery look like a normal one.
     *
     * @return array{source:?MediaSource,fell_back:bool,from:?MediaSource}
     */
    public function resolve(MediaFile $media, ?MediaSource $requested = null): array
    {
        $ordered = $this->order($media);
        if ($ordered->isEmpty()) return ['source' => null, 'fell_back' => false, 'from' => null];

        $wanted = $requested ?: $ordered->firstWhere('is_primary', true) ?: $ordered->first();

        // A source that is enabled and not known to be broken is used as asked.
        if ($wanted->is_enabled && $wanted->status !== 'broken') {
            return ['source' => $wanted, 'fell_back' => false, 'from' => null];
        }

        $alternative = $ordered->first(fn (MediaSource $source) => (int) $source->id !== (int) $wanted->id && $source->status !== 'broken');

        return $alternative
            ? ['source' => $alternative, 'fell_back' => true, 'from' => $wanted]
            : ['source' => $wanted, 'fell_back' => false, 'from' => null];
    }

    /** Assets with at least one source the portal believes is broken. */
    public function brokenAssets(?int $departmentId = null): \Illuminate\Support\Collection
    {
        return MediaFile::query()
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->whereHas('sources', fn ($q) => $q->where('status', 'broken')->where('is_enabled', true))
            ->with(['sources' => fn ($q) => $q->orderByDesc('is_primary')])
            ->limit(200)->get();
    }

    /**
     * The related-asset graph around one asset (F43).
     *
     * Two hops, because one hop is a list and three is a diagram nobody
     * reads. Relations are stored one way and read both ways: an asset
     * related to this one is related whichever row recorded it.
     *
     * @return array{nodes:array<int,array<string,mixed>>,edges:array<int,array{from:int,to:int}>}
     */
    public function relatedGraph(MediaFile $media, int $hops = 2): array
    {
        $seen = [(int) $media->id];
        $edges = [];
        $frontier = [(int) $media->id];

        for ($hop = 0; $hop < max(1, min(3, $hops)) && $frontier; $hop++) {
            $rows = DB::table('media_related_assets')
                ->where(fn ($q) => $q->whereIn('media_file_id', $frontier)->orWhereIn('related_media_file_id', $frontier))
                ->limit(500)->get(['media_file_id', 'related_media_file_id']);

            $next = [];
            foreach ($rows as $row) {
                $from = (int) $row->media_file_id;
                $to = (int) $row->related_media_file_id;
                $key = min($from, $to).':'.max($from, $to);
                $edges[$key] = ['from' => $from, 'to' => $to];

                foreach ([$from, $to] as $id) {
                    if (!in_array($id, $seen, true)) { $seen[] = $id; $next[] = $id; }
                }
            }
            $frontier = $next;
        }

        $nodes = MediaFile::whereIn('id', $seen)->get(['id', 'name', 'type', 'asset_status', 'access_policy'])
            ->map(fn (MediaFile $file) => [
                'id' => (int) $file->id,
                'name' => $file->name,
                'type' => $file->type,
                'asset_status' => $file->asset_status,
                'is_root' => (int) $file->id === (int) $media->id,
                'source_count' => $file->sources()->count(),
            ])->values()->all();

        return ['nodes' => $nodes, 'edges' => array_values($edges)];
    }
}
