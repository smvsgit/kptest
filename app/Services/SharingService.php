<?php

namespace App\Services;

use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\MediaShare;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Explicit sharing: inherited from folders, overridable per asset (F26).
 *
 * The review asked for registered-user shares, inherited permissions, child
 * overrides and external default-deny. The rules are small enough to state in
 * full:
 *
 *   1. A share names one file or one folder, and one person or one group.
 *   2. A folder share reaches everything inside it, however deep.
 *   3. The nearest share wins. A share on the file beats a share on its
 *      folder; a share on a folder beats one on its parent.
 *   4. At the same distance, the most generous wins - being in two groups
 *      should not take access away.
 *   5. 'none' is a real permission. It is how a folder share is cancelled for
 *      one file inside it, which is clearer than asking someone to restructure
 *      their folders around a sharing decision.
 *   6. An external member starts with nothing. Not "nothing private" -
 *      nothing. Only shares reach them.
 *
 * A share does not change an asset. Public / Protected / Private still say
 * what the library as a whole may see.
 */
class SharingService
{
    private const RANK = ['none' => 0, 'view' => 1, 'download' => 2];

    /** @var array<string,mixed> */
    private array $cache = [];

    // ------------------------------------------------------------ lookups

    /** The live shares that reach this person, directly or through a group. */
    public function sharesFor(User $user): \Illuminate\Support\Collection
    {
        return $this->cache['shares:'.$user->id] ??= MediaShare::query()
            ->live()
            ->where(function (Builder $q) use ($user) {
                $q->where('user_id', $user->id);
                $groupIds = $user->groups()->pluck('user_groups.id')->all();
                if ($groupIds) $q->orWhereIn('user_group_id', $groupIds);
            })
            ->get();
    }

    /** File ids shared to this person with something better than 'none'. */
    public function sharedFileIds(User $user): array
    {
        return $this->sharesFor($user)
            ->where('shareable_type', 'file')
            ->where('permission', '!=', 'none')
            ->pluck('shareable_id')->map('intval')->unique()->values()->all();
    }

    /** Folder ids shared to this person, and every folder beneath them. */
    public function sharedFolderIds(User $user, bool $withDescendants = true): array
    {
        $roots = $this->sharesFor($user)
            ->where('shareable_type', 'folder')
            ->where('permission', '!=', 'none')
            ->pluck('shareable_id')->map('intval')->unique()->values()->all();

        if (!$withDescendants || !$roots) return $roots;

        return $this->withDescendants($roots);
    }

    /**
     * Expand folder ids to include everything beneath them.
     *
     * Done in a few flat queries rather than a recursive CTE, because the two
     * supported engines spell recursion differently and the folder table is
     * small. The depth cap is the same one templates use.
     *
     * @param  array<int,int>  $ids
     * @return array<int,int>
     */
    public function withDescendants(array $ids): array
    {
        $all = $ids;
        $frontier = $ids;

        for ($depth = 0; $depth < 12 && $frontier; $depth++) {
            $frontier = MediaFolder::whereIn('parent_id', $frontier)
                ->whereNotIn('id', $all)
                ->pluck('id')->map('intval')->all();
            $all = array_merge($all, $frontier);
        }

        return array_values(array_unique($all));
    }

    // ------------------------------------------------------- the decision

    /**
     * What this person may do with this asset by virtue of a share.
     *
     * Returns 'none', 'view' or 'download'. 'none' means no share reaches it,
     * or a share explicitly says no - from here both are the same answer, and
     * the caller falls back to the ordinary policy rules.
     */
    public function permissionFor(User $user, MediaFile $media): string
    {
        $shares = $this->sharesFor($user);
        if ($shares->isEmpty()) return 'none';

        // Distance 0: the asset itself.
        $best = $this->bestOf($shares->where('shareable_type', 'file')->where('shareable_id', (int) $media->id));
        if ($best !== null) return $best;

        // Then each folder on the way up, nearest first.
        $folderShares = $shares->where('shareable_type', 'folder');
        if ($folderShares->isEmpty()) return 'none';

        $folder = $media->folder_id ? MediaFolder::find($media->folder_id) : null;
        for ($depth = 0; $folder && $depth < 20; $depth++) {
            $best = $this->bestOf($folderShares->where('shareable_id', (int) $folder->id));
            if ($best !== null) return $best;
            $folder = $folder->parent;
        }

        return 'none';
    }

    /** The most generous of several shares at the same distance, or null. */
    private function bestOf(\Illuminate\Support\Collection $shares): ?string
    {
        if ($shares->isEmpty()) return null;

        $best = 'none';
        foreach ($shares as $share) {
            if (self::RANK[$share->permission] > self::RANK[$best]) $best = $share->permission;
        }

        return $best;
    }

    /** Does a share let this person see the asset at all? */
    public function canSee(User $user, MediaFile $media): bool
    {
        return $this->permissionFor($user, $media) !== 'none';
    }

    public function canDownload(User $user, MediaFile $media): bool
    {
        return $this->permissionFor($user, $media) === 'download';
    }

    // ---------------------------------------------------------- the query

    /**
     * Files a share explicitly says no to, so a folder share cannot carry them.
     *
     * A file that another share at the same distance allows is not denied -
     * rule 4 says the most generous wins, and being in two groups must not
     * take access away.
     */
    public function deniedFileIds(User $user): array
    {
        $allowed = $this->sharedFileIds($user);

        return $this->sharesFor($user)
            ->where('shareable_type', 'file')
            ->where('permission', 'none')
            ->pluck('shareable_id')->map('intval')->unique()
            ->reject(fn (int $id) => in_array($id, $allowed, true))
            ->values()->all();
    }

    /**
     * Narrow a query to what shares reach.
     *
     * Used on its own for an external member, who gets nothing else, and as
     * one more OR branch for everybody else.
     */
    public function constrainToShares(Builder $query, User $user): Builder
    {
        $fileIds = $this->sharedFileIds($user);
        $folderIds = $this->sharedFolderIds($user);

        if (!$fileIds && !$folderIds) return $query->whereRaw('1 = 0');

        return $query
            ->where(fn (Builder $q) => $this->shareBranch($q, $fileIds, $folderIds))
            // A file the share says no to is not carried in by its folder.
            ->when($this->deniedFileIds($user), fn (Builder $q, array $denied) => $q->whereNotIn('id', $denied));
    }

    /** The same condition, for adding to an existing OR group. */
    public function shareBranch(Builder $query, array $fileIds, array $folderIds): Builder
    {
        return $query->when($fileIds, fn (Builder $q) => $q->orWhereIn('id', $fileIds))
            ->when($folderIds, fn (Builder $q) => $q->orWhereIn('folder_id', $folderIds));
    }

    /** Everything shared with this person, for a Shared with me screen. */
    public function sharedWith(User $user): Builder
    {
        return $this->constrainToShares(MediaFile::query(), $user);
    }
}
