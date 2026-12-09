<?php

namespace App\Http\Controllers;

use App\Models\MediaFile;
use App\Models\MediaFolder;
use App\Models\MediaShare;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\AuditService;
use App\Services\MediaAccessService;
use App\Services\SharingService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Explicit shares: who this asset or folder has been given to (F26).
 *
 * Sharing is a custody decision, so only someone who already holds custody
 * may make one - a Super Admin, the owning department's admin, or the
 * person who uploaded or owns the asset. Everyone else can ask for access
 * through the existing request workflow, which is what it is for.
 *
 * Every share is audited with who it reaches and what it grants. A share
 * that reaches someone outside the portal does not exist: the recipient is
 * always a registered account or a group of them.
 */
class MediaShareController extends Controller
{
    public function __construct(private SharingService $sharing, private MediaAccessService $access) {}

    /** Who an asset or a folder is shared with. */
    public function index(Request $request, string $type, int $id)
    {
        $target = $this->target($request, $type, $id);

        return response()->json([
            'shares' => MediaShare::query()
                ->where('shareable_type', $type)->where('shareable_id', $id)
                ->with(['user:id,name,email', 'group:id,name'])
                ->orderByDesc('id')->get()
                ->map(fn (MediaShare $share) => [
                    'id' => (int) $share->id,
                    'permission' => $share->permission,
                    'user' => $share->user ? ['id' => (int) $share->user->id, 'name' => $share->user->name, 'email' => $share->user->email] : null,
                    'group' => $share->group ? ['id' => (int) $share->group->id, 'name' => $share->group->name] : null,
                    'expires_at' => $share->expires_at?->toIso8601String(),
                    'expired' => $share->hasExpired(),
                    'note' => $share->note,
                ])->all(),
            'name' => $target instanceof MediaFile ? $target->name : $target->name,
        ]);
    }

    public function store(Request $request, string $type, int $id, AuditService $audit)
    {
        $target = $this->target($request, $type, $id);

        $data = $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'user_group_id' => 'nullable|integer|exists:user_groups,id',
            'permission' => ['required', Rule::in(MediaShare::PERMISSIONS)],
            'expires_at' => 'nullable|date|after:now',
            'note' => 'nullable|string|max:500',
        ]);

        // One recipient per share. "Everyone" is a policy, not a share, and
        // the portal already has policies.
        abort_if(empty($data['user_id']) === empty($data['user_group_id']), 422, __('messages.share.one_recipient'));

        $share = MediaShare::updateOrCreate(
            [
                'shareable_type' => $type, 'shareable_id' => $id,
                'user_id' => $data['user_id'] ?? null, 'user_group_id' => $data['user_group_id'] ?? null,
            ],
            [
                'permission' => $data['permission'],
                'expires_at' => $data['expires_at'] ?? null,
                'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
            ],
        );

        $audit->log($request, 'share.granted', $target, 'Share granted.', [
            'shareable_type' => $type, 'shareable_id' => $id,
            'permission' => $share->permission,
            'user_id' => $share->user_id, 'user_group_id' => $share->user_group_id,
            'expires_at' => $share->expires_at?->toIso8601String(),
        ]);

        return response()->json(['id' => (int) $share->id, 'message' => __('messages.share.granted')], 201);
    }

    public function destroy(Request $request, MediaShare $mediaShare, AuditService $audit)
    {
        $target = $this->target($request, $mediaShare->shareable_type, (int) $mediaShare->shareable_id);

        $audit->log($request, 'share.revoked', $target, 'Share revoked.', [
            'shareable_type' => $mediaShare->shareable_type, 'shareable_id' => (int) $mediaShare->shareable_id,
            'user_id' => $mediaShare->user_id, 'user_group_id' => $mediaShare->user_group_id,
        ]);
        $mediaShare->delete();

        return response()->json(['deleted' => true, 'message' => __('messages.share.revoked')]);
    }

    /** Everything shared with the person asking. */
    public function sharedWithMe(Request $request)
    {
        $user = $request->user();

        $files = $this->sharing->sharedWith($user)
            ->orderByDesc('id')->limit(500)
            ->get(['id', 'name', 'type', 'size', 'folder_id', 'department_id', 'asset_status', 'access_policy', 'created_at']);

        return response()->json([
            'files' => $files->map(fn (MediaFile $file) => [
                'id' => (int) $file->id,
                'name' => $file->name,
                'type' => $file->type,
                'size' => (int) $file->size,
                'asset_status' => $file->asset_status,
                'permission' => $this->sharing->permissionFor($user, $file),
                'created_at' => optional($file->created_at)->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    /** Candidates to share with, so the screen is not a free-text box. */
    public function recipients(Request $request)
    {
        $search = trim((string) $request->input('q', ''));

        return response()->json([
            'users' => User::query()
                ->where('id', '!=', $request->user()->id)
                ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                    ->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')))
                ->orderBy('name')->limit(25)->get(['id', 'name', 'email', 'role'])->all(),
            'groups' => UserGroup::query()->where('is_active', true)
                ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
                ->orderBy('name')->limit(25)->get(['id', 'name'])->all(),
        ]);
    }

    // --------------------------------------------------------------- bits

    /** The thing being shared, and the check that this person may share it. */
    private function target(Request $request, string $type, int $id): MediaFile|MediaFolder
    {
        abort_unless(in_array($type, MediaShare::TYPES, true), 404);
        $user = $request->user();

        if ($type === 'file') {
            $media = MediaFile::findOrFail($id);
            abort_unless($this->canShareFile($media, $user), 403, __('messages.share.not_yours'));

            return $media;
        }

        $folder = MediaFolder::findOrFail($id);
        abort_unless(
            $user->role === 'super-admin'
            || ($user->role === 'department-admin' && (int) $folder->department_id === (int) $user->department_id),
            403, __('messages.share.not_yours'),
        );

        return $folder;
    }

    private function canShareFile(MediaFile $media, User $user): bool
    {
        if ($user->role === 'super-admin') return true;
        if ((int) $media->department_id !== (int) $user->department_id) return false;

        return $user->role === 'department-admin'
            || (int) $media->uploaded_by === (int) $user->id
            || (int) $media->owner_user_id === (int) $user->id;
    }
}
