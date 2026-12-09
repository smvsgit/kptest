<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\MediaFolder;
use App\Models\MediaFile;
use App\Jobs\ProcessMediaFile;
use App\Services\SearchIndexService;
use App\Services\AuditService;
use App\Services\MediaAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Models\SystemSetting;
use App\Services\UploadPolicyService;
use App\Services\StorageQuotaService;

class MediaFileController extends Controller
{
    public function store(Request $request, UploadPolicyService $uploadPolicy, AuditService $audit, StorageQuotaService $quota)
    {
        $request->validate([
            'file'           => 'required|file',
            // A deferred upload is describing nothing yet, so it has no category
            // to send. It is forced to draft below and cannot leave draft until
            // the inspector fills the required fields in, category included.
            'category_id'    => [$request->boolean('defer_metadata') ? 'nullable' : 'required', 'exists:categories,id'],
            'subcategory_id' => 'nullable|exists:subcategories,id',
            'tags'           => 'nullable|string',
            'access_policy'  => 'required|in:public,protected,private',
            'download_allowed' => 'nullable|boolean',
            'year' => 'nullable|integer|min:1800|max:2500',
            'country_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','country')->where('is_active',true)],
            'state_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','state')->where('is_active',true)],
            'city_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','city')->where('is_active',true)],
            'mandir_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','mandir')->where('is_active',true)],
            'event_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','event')->where('is_active',true)],
            'person_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','person')->where('is_active',true)],
            'language_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','language')->where('is_active',true)],
            'media_type_id' => ['nullable', Rule::exists('master_data_values','id')->where('type','media_type')->where('is_active',true)],
            'description' => 'nullable|string|max:5000',
            'internal_remarks' => 'nullable|string|max:5000',
            'source_type' => 'nullable|in:local,nas,google-drive,youtube',
            'asset_status' => 'nullable|in:draft,active',
            'folder_id' => 'nullable|exists:media_folders,id',
            // A folder upload sends the path the browser saw, so the folder
            // chain is recreated instead of flattening into one bucket.
            'folder_path' => 'nullable|string|max:1000',
            // Deferred metadata: store the bytes now, describe them afterwards.
            // The asset stays a draft, and the lifecycle still refuses to
            // approve or publish it until the required fields are filled.
            'defer_metadata' => 'nullable|boolean',
            'watermark_enabled' => 'nullable|boolean',
            // Roles explicitly granted sight of this asset, on top of the policy.
            'visible_role_ids' => 'nullable|array|max:20',
            'visible_role_ids.*' => ['integer', Rule::exists('portal_roles','id')->where('is_active', true)],
        ]);
        $this->enforceMetadataRequirements($request);

        $file = $request->file('file');
        $uploadPolicy->validateUploadedFile($file);
        $name = $file->getClientOriginalName();
        $ext  = strtolower($file->getClientOriginalExtension());
        $type = $this->resolveType($ext);
        $size = $file->getSize();
        // The destination folder owns the asset. Taking the department from the
        // uploader instead put every Super Admin upload in the system
        // "Unassigned" department, where the folder pane could not see it. (F03.)
        $targetFolder = $request->folder_id ? MediaFolder::find((int) $request->folder_id) : null;
        if ($targetFolder) $this->assertFolderWritable($request, $targetFolder);
        $departmentId = $targetFolder?->department_id
            ?? $request->user()?->department_id
            ?? Department::where('is_system', true)->value('id');
        if ($departmentId) $quota->assertCanStore((int)$departmentId,(int)$size);
        $path = $file->store("uploads/{$type}s", 'media');

        // A folder upload names its own destination; a plain upload keeps
        // whatever folder the screen had open.
        $folderId = $targetFolder ? (int) $targetFolder->id : null;
        if ($departmentId && $request->filled('folder_path')) {
            $folderId = app(\App\Services\FolderPathService::class)->resolveForUpload(
                (string) $request->input('folder_path'),
                (int) $departmentId,
                (int) $request->user()->id,
                $folderId
            );
        }

        $thumbnailPath = null;
        $resolution    = null;

        if ($type === 'image') {
            [$w, $h] = @getimagesize($file->getRealPath()) ?: [null, null];
            if ($w && $h) $resolution = "{$w}x{$h}";
        }

        $tags = $request->tags
            ? array_map('trim', explode(',', $request->tags))
            : [];

        $media = MediaFile::create([
            'name'           => $name,
            'type'           => $type,
            'size'           => $size,
            'category_id'    => $request->category_id,
            'subcategory_id' => $request->subcategory_id,
            'department_id'  => $departmentId,
            'folder_id' => $folderId,
            'watermark_enabled' => $request->has('watermark_enabled') ? $request->boolean('watermark_enabled') : null,
            'year' => $request->integer('year') ?: null,
            'country_id' => $request->country_id, 'state_id' => $request->state_id, 'city_id' => $request->city_id, 'mandir_id' => $request->mandir_id,
            'event_id' => $request->event_id, 'person_id' => $request->person_id, 'language_id' => $request->language_id, 'media_type_id' => $request->media_type_id,
            'description' => $request->description, 'internal_remarks' => $request->internal_remarks,
            'source_type' => $request->input('source_type','local'), 'asset_status' => $request->boolean('defer_metadata') ? 'draft' : $request->input('asset_status','draft'),
            'access_policy'  => $request->access_policy,
            'download_allowed' => $request->boolean('download_allowed', true),
            'tags'           => $tags,
            'resolution'     => $resolution,
            'file_path'      => $path,
            'thumbnail_path' => $thumbnailPath,
            'uploaded_by'=>$request->user()?->id,'owner_user_id'=>$request->user()?->id,
        ]);

        // What the folder knows, the asset now knows. A project tree says
        // which project, stage and scene an upload belongs to; before this it
        // was typed again on every file, or left blank. (Review F29.)
        $inherited = app(\App\Services\FolderContextService::class)->applyTo($media);

        $this->syncRoleGrants($request, $media);

        ProcessMediaFile::dispatch($media->id);
        $audit->log($request, 'media.uploaded', $media, 'Media uploaded.', [
            'inherited_from_folder' => $inherited ?: null,
            'name'=>$media->name,'size'=>$media->size,'type'=>$media->type,'department_id'=>$media->department_id,
            'category_id'=>$media->category_id,'access_policy'=>$media->access_policy,'source_type'=>$media->source_type,'visible_role_ids'=>$media->visibleToRoles()->pluck('portal_roles.id')->all(),
        ]);

        return response()->json(array_filter([
            'message' => __('messages.upload.succeeded'),
            'id' => $media->id,
            // What the folder filled in, so the upload tray can say so rather
            // than leaving the user to wonder where the year came from.
            'inherited' => $inherited ?: null,
        ], fn ($value) => $value !== null), 201);
    }

    /**
     * One asset, in the same shape the grid hands to the preview.
     *
     * The folder workspace had no way to open a file at all - double-clicking
     * one did nothing. Rather than build a second preview there, it asks for
     * the asset here and opens the preview Browse already uses, so there is
     * one preview in the portal and not two. Reported on 28 November 2026.
     */
    public function show(Request $request, MediaFile $mediaFile, MediaAccessService $access, \App\Services\IntegrationHealthService $integrationHealth)
    {
        $user = $request->user();
        abort_unless($access->canSeeMetadata($mediaFile, $user), 403, __('messages.access.denied'));

        $mediaFile->load([
            'uploader.department', 'department', 'category', 'subcategory',
            'country', 'state', 'city', 'mandir', 'event', 'person', 'language', 'mediaType',
            'sources.connection', 'visibleToRoles:id,name',
            'favorites' => fn ($q) => $q->where('user_id', $user->id),
            'accessRequests' => fn ($q) => $q->where('user_id', $user->id)->latest('id'),
        ]);

        foreach ($access->presentation($mediaFile, $user) as $key => $value) {
            $mediaFile->setAttribute($key, $value);
        }
        $canManage = $access->canManageLifecycle($mediaFile, $user);
        $mediaFile->setAttribute('can_manage_policy', $access->canManagePolicy($mediaFile, $user));
        $mediaFile->setAttribute('is_favorite', $mediaFile->favorites->isNotEmpty());
        $mediaFile->setAttribute('source_items', $mediaFile->sources->map(
            fn ($src) => $integrationHealth->publicSource($src, $canManage)
        )->values());
        $mediaFile->setAttribute('source_health_status',
            $mediaFile->sources->contains(fn ($src) => in_array($src->status, ['missing', 'broken'], true))
                ? 'broken'
                : ($mediaFile->sources->contains(fn ($src) => $src->status === 'active') ? 'active' : 'inactive'));
        $mediaFile->makeHidden('sources');

        return response()->json(['file' => $mediaFile]);
    }

    public function updateAccessPolicy(Request $request, MediaFile $mediaFile, MediaAccessService $access, AuditService $audit, SearchIndexService $searchIndex)
    {
        abort_unless($access->canManagePolicy($mediaFile, $request->user()), 403);
        $data = $request->validate([
            'access_policy' => 'required|in:public,protected,private',
            'download_allowed' => 'required|boolean',
        ]);
        $before = ['access_policy' => $mediaFile->access_policy, 'download_allowed' => $mediaFile->download_allowed];
        $mediaFile->update($data);
        $searchIndex->upsert($mediaFile->fresh(['category','subcategory','department']));
        $audit->log($request, 'media.access-policy.updated', $mediaFile, 'Media access policy updated.', [
            'before' => $before,
            'after' => $data,
        ]);
        return response()->json(['message' => __('messages.file.policy_updated')]);
    }

    public function bulkDelete(Request $request, SearchIndexService $searchIndex, AuditService $audit)
    {
        $request->validate(['ids' => 'required|array|min:1', 'ids.*' => 'integer']);

        $query = MediaFile::whereIn('id', $request->ids);
        if ($request->user()?->role === 'department-admin') {
            $allowedCount = (clone $query)->where('department_id', $request->user()->department_id)->count();
            if ($allowedCount !== count($request->ids)) {
                abort(403, __('messages.file.own_department_only'));
            }
            $query->where('department_id', $request->user()->department_id);
        }

        $files = $query->get();
        foreach ($files as $file) {
            $id = $file->id;
            $audit->log($request, 'media.recycle-bin.moved', $file, 'Media moved to Recycle Bin.', [
                'name' => $file->name, 'current_version' => $file->current_version,
            ]);
            $file->delete(); // SoftDeletes: bytes and immutable versions are retained.
            $searchIndex->delete($id);
        }

        $message = __('messages.file.moved_to_recycle_bin', ['count' => count($files)]);

        // Inertia follows a redirect correctly; fetch follows it with the same
        // method, so DELETE lands on a route that does not take DELETE and the
        // caller is told the delete failed when it did not. The folder
        // workspace calls this with fetch. (Same cause as the folder rename
        // and delete reported on 28 November 2026.)
        return $request->expectsJson()
            ? response()->json(['deleted' => count($files), 'message' => $message])
            : back()->with('success', $message);
    }



    /**
     * Only Super Admin and Department Admin may widen who can see an asset, so
     * an upload from anyone else silently carries no grants rather than failing.
     */
    private function syncRoleGrants(Request $request, MediaFile $media): void
    {
        if (!in_array($request->user()?->role, ['super-admin','department-admin'], true)) return;
        $ids = array_values(array_unique(array_map('intval', (array) $request->input('visible_role_ids', []))));
        if (!$ids) return;
        $media->visibleToRoles()->sync(array_fill_keys($ids, ['granted_by' => $request->user()->id]));
    }

    private function enforceMetadataRequirements(Request $request): void
    {
        $settings = SystemSetting::valueFor('metadata.settings', []);
        // A deferred upload skips the required-field gate only. Whatever values
        // it does send are still checked, and the asset cannot leave draft
        // until it is fully described.
        if (! $request->boolean('defer_metadata')) {
            // The destination folder answers first. An upload into a project
            // tree should not be refused for a year the folder already knows;
            // that was the whole of F29 seen from the upload end.
            $values = $request->all();
            $departmentId = $request->user()?->department_id;
            if ($request->filled('folder_id')) {
                $folder = MediaFolder::find((int) $request->input('folder_id'));
                $departmentId = $folder?->department_id ?? $departmentId;
                foreach (app(\App\Services\FolderContextService::class)->forFolder($folder) as $key => $value) {
                    if (blank($values[$key] ?? null)) $values[$key] = $value;
                }
            }
            // The workspace that will own the asset decides which fields are
            // required, not the one the uploader happens to sit in. (F25.)
            $missing = app(\App\Services\MetadataRequirementService::class)
                ->missingFromValues($values, $settings, $departmentId ? (int) $departmentId : null);
            if ($missing) abort(422, __('messages.upload.metadata_missing', ['fields' => implode(', ', $missing)]));
        }
        $min=(int)($settings['years_min'] ?? 1950); $max=(int)($settings['years_max'] ?? ((int)date('Y')+2));
        if ($request->filled('year') && ($request->integer('year')<$min || $request->integer('year')>$max)) abort(422, __('messages.upload.year_range', ['min' => $min, 'max' => $max]));
        app(\App\Services\LocationHierarchyService::class)->assertValid($request->only(\App\Services\LocationHierarchyService::FIELDS));
    }

    /**
     * What a version replacement may carry.
     *
     * This used to be a second hardcoded list of extensions, separate from
     * the upload policy an administrator actually edits - so a .blend passed
     * preflight and was still refused here, and the two could disagree about
     * anything else too (review F31). There is one answer now, and it is the
     * configured one.
     *
     * @return array<int,string>
     */
    public static function allowedExtensions(): array
    {
        return app(\App\Services\UploadPolicyService::class)->settings()['allowed_extensions'] ?? [];
    }

    private function resolveType(string $ext): string
    {
        // One place decides what kind a file is (review F31).
        return app(\App\Services\MediaTypeService::class)->forExtension($ext);
    }

    /**
     * A folder may only receive an upload from someone who can reach it:
     * Super Admin everywhere, everyone else inside their own department.
     */
    private function assertFolderWritable(Request $request, MediaFolder $folder): void
    {
        $user = $request->user();
        abort_unless(
            $user && ($user->role === 'super-admin' || (int) $folder->department_id === (int) $user->department_id),
            403,
            __('messages.folder.own_department_only')
        );
    }
}
