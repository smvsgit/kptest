<?php

namespace App\Services;

use App\Models\ApprovalDelegation;
use App\Models\MediaAccessRequest;
use App\Models\MediaFile;
use App\Models\SystemSetting;
use App\Services\SharingService;
use App\Services\WorkspaceService;
use App\Services\FolderPathService;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;

class MediaAccessService
{
    public function applyVisibility(Builder $query, User $user): Builder
    {
        if ($user->role === 'super-admin') return $query;

        $sharing = app(SharingService::class);

        // An external member starts with nothing - not "nothing private",
        // nothing. Only what has been shared reaches them. (Review F26.)
        if (app(WorkspaceService::class)->isExternal($user)) {
            return $sharing->constrainToShares($query, $user);
        }

        $roleId = $user->effectivePortalRoleId();
        $sharedFiles = $sharing->sharedFileIds($user);
        $sharedFolders = $sharing->sharedFolderIds($user);
        $denied = $sharing->deniedFileIds($user);

        return $query->where(function (Builder $q) use ($user, $roleId, $sharing, $sharedFiles, $sharedFolders) {
            $q->whereIn('access_policy', ['public', 'protected']);
            if ($user->department_id) {
                $q->orWhere(fn (Builder $private) => $private->where('access_policy', 'private')->where('department_id', $user->department_id));
            }
            // A role grant is explicit authorization, so it reaches private
            // assets in other departments too.
            if ($roleId) {
                $q->orWhereHas('visibleToRoles', fn ($r) => $r->where('portal_roles.id', $roleId)->where('portal_roles.is_active', true));
            }
            // So does a share, which is the same kind of statement made about
            // one person rather than about a role.
            $sharing->shareBranch($q, $sharedFiles, $sharedFolders);
        })->when($denied, function (Builder $q, array $ids) use ($user) {
            // Only where the share was the reason it would have been visible.
            // A colleague in the owning department does not lose sight of an
            // asset because somebody cancelled their folder share.
            $q->where(fn (Builder $inner) => $inner->whereNotIn('id', $ids)
                ->orWhereIn('access_policy', ['public', 'protected'])
                ->orWhere('department_id', $user->department_id));
        });
    }

    /** What an explicit share says about this asset for this person. */
    private function sharePermission(MediaFile $media, User $user): string
    {
        return app(SharingService::class)->permissionFor($user, $media);
    }

    /** Does this user hold a role the asset was explicitly granted to? */
    public function hasRoleGrant(MediaFile $media, User $user): bool
    {
        $roleId = $user->effectivePortalRoleId();
        if (!$roleId) return false;

        if ($media->relationLoaded('visibleToRoles')) {
            return $media->visibleToRoles->contains(fn ($role) => (int) $role->id === $roleId && $role->is_active);
        }

        return $media->visibleToRoles()->where('portal_roles.id', $roleId)->where('portal_roles.is_active', true)->exists();
    }

    public function canSeeMetadata(MediaFile $media, User $user): bool
    {
        if (($user->status ?? 'active') !== 'active') return false;
        if ($user->role === 'super-admin') return true;

        $share = $this->sharePermission($media, $user);
        if ($share !== 'none') return true;

        // Default-deny for an external member: no share, nothing to see.
        if (app(WorkspaceService::class)->isExternal($user)) return false;

        if ($media->access_policy !== 'private') return true;
        return $this->sameDepartment($media, $user) || $this->hasRoleGrant($media, $user);
    }

    /**
     * Who already holds authority over an asset and therefore never has to go
     * through the Request Access workflow: Super Admin, the owning department's
     * admin (they are the approver for it) and the asset's own uploader/owner.
     *
     * BR-02 requires everyone else — including ordinary members of the owning
     * department — to be approved before protected content unlocks.
     */
    private function hasCustodyOf(MediaFile $media, User $user): bool
    {
        if ($user->role === 'super-admin') return true;
        if (!$this->sameDepartment($media, $user)) return false;
        if ($user->role === 'department-admin') return true;
        return ((int) $media->uploaded_by === (int) $user->id)
            || ((int) $media->owner_user_id === (int) $user->id);
    }

    public function canPreview(MediaFile $media, User $user): bool
    {
        if (!$this->canSeeMetadata($media, $user)) return false;
        if ($this->hasCustodyOf($media, $user)) return true;
        // A share is an explicit decision about this person and this asset,
        // so it stands on its own without an access request.
        if ($this->sharePermission($media, $user) !== 'none') return true;
        // An explicit role grant authorises the content itself, which is what
        // distinguishes it from merely being able to see the record exists.
        if ($this->hasRoleGrant($media, $user)) return true;
        if ($media->access_policy === 'public') return true;
        // Private content stays inside the owning department (BR-03).
        if ($media->access_policy === 'private') return $this->sameDepartment($media, $user);
        // Protected content is locked until an approval exists (BR-02).
        return $this->approvedRequest($media, $user) !== null;
    }

    public function canDownload(MediaFile $media, User $user): bool
    {
        if (!$media->download_allowed || !$this->canSeeMetadata($media, $user)) return false;
        if ($this->hasCustodyOf($media, $user)) return true;
        // Viewing and downloading are granted separately, so a view share
        // does not quietly become a download.
        if ($this->sharePermission($media, $user) === 'download') return true;
        if (app(WorkspaceService::class)->isExternal($user)) return false;
        if ($this->hasRoleGrant($media, $user)) return true;
        if ($media->access_policy === 'public') return true;
        if ($media->access_policy === 'private') return $this->sameDepartment($media, $user);
        return $this->approvedRequest($media, $user)?->access_level === 'download';
    }

    public function canRequest(MediaFile $media, User $user): bool
    {
        if (($user->status ?? 'active') !== 'active' || $media->access_policy !== 'protected') return false;
        // An external member has no request route. They are shared with, by
        // someone who decided to; that is the whole of their access.
        if (app(WorkspaceService::class)->isExternal($user)) return false;
        if ($this->sharePermission($media, $user) === 'download') return false;
        // Custodians and granted roles already have access, so they have
        // nothing to request.
        if ($this->hasCustodyOf($media, $user) || $this->hasRoleGrant($media, $user)) return false;
        $latest=$this->latestRequest($media,$user);
        if(!$latest||in_array($latest->status,['rejected','more-info','expired','revoked','cancelled'],true))return true;
        if($latest->status==='approved'&&($latest->revoked_at||($latest->expires_at&&$latest->expires_at->isPast())))return true;
        return $latest->status==='approved'&&$latest->access_level==='view'&&$media->download_allowed;
    }

    public function latestRequest(MediaFile $media, User $user): ?MediaAccessRequest
    {
        if ($media->relationLoaded('accessRequests')) return $media->accessRequests->where('user_id',$user->id)->sortByDesc('id')->first();
        return $media->accessRequests()->where('user_id',$user->id)->latest('id')->first();
    }

    public function approvedRequest(MediaFile $media, User $user): ?MediaAccessRequest
    {
        $valid = fn ($q) => $q->where('user_id',$user->id)->where('status','approved')->whereNull('revoked_at')->where(function($e){$e->whereNull('expires_at')->orWhere('expires_at','>',now());});
        if ($media->relationLoaded('accessRequests')) {
            return $media->accessRequests->where('user_id',$user->id)->where('status','approved')->whereNull('revoked_at')->filter(fn($r)=>!$r->expires_at||$r->expires_at->isFuture())->sortByDesc('id')->first();
        }
        return $valid($media->accessRequests())->latest('id')->first();
    }

    public function presentation(MediaFile $media, User $user): array
    {
        $latest = $this->latestRequest($media, $user);
        $approved = $this->approvedRequest($media, $user);
        return [
            'can_preview'=>$this->canPreview($media,$user),'can_download'=>$this->canDownload($media,$user),'can_request_access'=>$this->canRequest($media,$user),
            'access_request_status'=>$latest?->status,'access_request_level'=>$latest?->access_level,'access_expires_at'=>$approved?->expires_at?->toIso8601String(),
            'temporary_download_url'=>$this->temporaryDownloadUrl($media,$user),
            'can_manage_lifecycle'=>$this->canManageLifecycle($media,$user),'can_archive'=>$this->canArchive($media,$user),
            // Where the access came from, so a screen can say "shared with
            // you" instead of leaving someone to guess.
            'share_permission'=>$this->sharePermission($media,$user),
            'folder_id'=>$media->folder_id?(int)$media->folder_id:null,
            'folder_path'=>app(FolderPathService::class)->pathById($media->folder_id?(int)$media->folder_id:null),
            'watermark_enabled_effective'=>$this->watermarkEnabled($media,$user),'watermark_text'=>SystemSetting::valueFor('watermark.settings',['text'=>config('branding.portal_name')])['text']??config('branding.portal_name'),
        ];
    }


    private function watermarkEnabled(MediaFile $media, User $user): bool
    {
        $s=SystemSetting::valueFor('watermark.settings',['enabled'=>false,'protected_only'=>true]);
        if($media->watermark_enabled !== null) return (bool)$media->watermark_enabled;
        if(!($s['enabled']??false)) return false;
        if(($s['protected_only']??true) && $media->access_policy!=='protected') return false;
        return $this->canPreview($media,$user);
    }

    public function temporaryDownloadUrl(MediaFile $media, User $user): ?string
    {
        if ($media->access_policy !== 'protected' || !$this->canDownload($media,$user) || $this->sameDepartment($media,$user) || $user->role==='super-admin') return null;
        $approved=$this->approvedRequest($media,$user); if(!$approved)return null;
        $mins=max(1,(int)(SystemSetting::valueFor('access.maturity',[])['signed_download_minutes']??15));
        $expires=now()->addMinutes($mins); if($approved->expires_at && $approved->expires_at->lt($expires))$expires=$approved->expires_at;
        return URL::temporarySignedRoute('files.approved-download',$expires,['mediaFile'=>$media->id,'request_id'=>$approved->id]);
    }

    public function canManagePolicy(MediaFile $media, User $user): bool { if($user->role==='super-admin')return true; return $user->hasPermission('manage_policy')&&$this->sameDepartment($media,$user); }
    public function canManageLifecycle(MediaFile $media, User $user): bool { if($user->role==='super-admin')return true; return $user->hasPermission('manage_lifecycle')&&$this->sameDepartment($media,$user); }
    public function canUploadVersion(MediaFile $media, User $user): bool { return $this->canManageLifecycle($media,$user); }
    public function canRestoreVersion(MediaFile $media, User $user): bool { if($user->role==='super-admin')return true; return $user->role==='department-admin'&&$user->hasPermission('manage_lifecycle')&&$this->sameDepartment($media,$user); }
    public function canArchive(MediaFile $media, User $user): bool { return $this->canRestoreVersion($media,$user); }
    public function canRestoreDeleted(MediaFile $media, User $user): bool { return $this->canRestoreVersion($media,$user); }

    public function activeDelegationFor(MediaAccessRequest $request, User $user): ?ApprovalDelegation
    {
        if(!$request->mediaFile?->department_id)return null;
        return ApprovalDelegation::activeNow()->where('department_id',$request->mediaFile->department_id)->where('delegate_user_id',$user->id)->first();
    }
    public function canReviewRequest(MediaAccessRequest $request, User $user): bool
    {
        if(($user->status??'active')!=='active')return false;
        if($user->role==='super-admin')return true;
        if($user->hasPermission('review_access')&&$user->department_id&&$request->mediaFile?->department_id===$user->department_id)return true;
        return $this->activeDelegationFor($request,$user)!==null;
    }
    private function sameDepartment(MediaFile $media, User $user): bool { return $user->department_id!==null&&$media->department_id===$user->department_id; }
}
