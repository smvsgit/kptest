<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ChunkUploadController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\FileDeliveryController;
use App\Http\Controllers\FontController;
use App\Http\Controllers\AppearanceSettingsController;
use App\Http\Controllers\AccessRequestController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\AiSearchSettingsController;
use App\Http\Controllers\SearchSettingsController;
use App\Http\Controllers\SearchDiscoveryController;
use App\Http\Controllers\MediaFileController;
use App\Http\Controllers\MediaLifecycleController;
use App\Http\Controllers\VersionChunkUploadController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\IntegrationHealthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\MediaSourceController;
use App\Http\Controllers\UploadSettingsController;
use App\Http\Controllers\BulkMediaController;
use App\Http\Controllers\MasterDataController;
use App\Http\Controllers\MetadataSettingsController;
use App\Http\Controllers\NotificationSettingsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ApprovalDelegationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PermissionSetController;
use App\Http\Controllers\SecuritySettingsController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\FeatureCompletionSettingsController;
use App\Http\Controllers\ContentOrganizationController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\LifecycleWorkflowController;
use App\Http\Controllers\ImportExportController;
use App\Http\Controllers\ScheduledReportController;
use App\Http\Controllers\UserGuideController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\RoleManagementController;
use App\Http\Controllers\UserGroupController;
use Illuminate\Support\Facades\Route;

// The language switch on the sign-in screens. Not guest-only: a signed-in user
// landing here (the two-factor challenge, say) may want it too, and it only
// ever writes a cookie.
Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

// Guest-only auth routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
    Route::get('/forgot-password', [PasswordResetController::class, 'requestForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'send'])->name('password.email')->middleware('throttle:5,1');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.update')->middleware('throttle:5,1');
});

Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

// Font assets are public application assets; upload/configuration remains Super Admin-only.
Route::get('/fonts/files/{fontFile}', [FontController::class, 'asset'])->name('fonts.asset');

// Authenticated routes
// The portal as an MCP server. A bearer token identifies the person every
// call acts as; there is no session and no CSRF here, which is why this route
// stands outside the web group. (Review F06.)
Route::post('/mcp', [\App\Http\Controllers\McpController::class, 'handle'])
    ->name('mcp')
    ->middleware(['mcp.token']);
Route::match(['get', 'delete'], '/mcp', fn () => response()->json([
    'jsonrpc' => '2.0',
    'error' => ['code' => -32600, 'message' => 'Send JSON-RPC 2.0 over POST.'],
    'id' => null,
], 405))->middleware(['mcp.token']);

Route::middleware('auth')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/user-guide', [UserGuideController::class, 'index'])->name('user-guide.index')->middleware('page:guide');
    Route::get('/user-guide/html', [UserGuideController::class, 'html'])->name('user-guide.html')->middleware('page:guide');
    Route::get('/user-guide/document', [UserGuideController::class, 'document'])->name('user-guide.document')->middleware('page:guide');
    Route::get('/two-factor-challenge', fn () => \Inertia\Inertia::render('Auth/TwoFactorChallenge'))->name('security.2fa.challenge-page');
    Route::post('/two-factor-challenge', [TwoFactorController::class, 'challenge'])->name('security.2fa.challenge');
    Route::post('/profile/two-factor/setup', [TwoFactorController::class, 'setup'])->name('security.2fa.setup');
    Route::post('/profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])->name('security.2fa.confirm');
    Route::delete('/profile/two-factor', [TwoFactorController::class, 'disable'])->name('security.2fa.disable');


    // Super Admin role simulation is a UI/testing aid only. Real backend
    // permissions always use the authenticated user's persisted role.
    Route::post('/simulate-role', [DashboardController::class, 'simulateRole'])
        ->name('simulate-role')
        ->middleware('role:super-admin');

    // Upload permissions: Super Admin, Department Admin, Department Operator.
    Route::post('/files/chunk', [ChunkUploadController::class, 'store'])
        ->name('files.chunk')->middleware(['role:super-admin,department-admin,department-operator','permission:upload','page:upload']);
    Route::get('/files/chunk/{uploadId}/status', [ChunkUploadController::class, 'status'])
        ->name('files.chunk-status')->middleware(['role:super-admin,department-admin,department-operator','permission:upload','page:upload']);
    Route::delete('/files/chunk/{uploadId}', [ChunkUploadController::class, 'cancel'])
        ->name('files.chunk-cancel')->middleware(['role:super-admin,department-admin,department-operator','permission:upload','page:upload']);
    Route::post('/files', [MediaFileController::class, 'store'])
        ->name('files.store')->middleware(['role:super-admin,department-admin,department-operator','permission:upload','page:upload']);
    Route::post('/files/upload-preflight', [UploadSettingsController::class, 'preflight'])
        ->name('files.upload-preflight')->middleware(['role:super-admin,department-admin,department-operator','permission:upload','page:upload']);
    Route::patch('/files/bulk-edit', [BulkMediaController::class, 'update'])
        ->name('files.bulk-edit')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);

    // All local media delivery flows through Laravel so v03.00 access policies can be enforced centrally.
    // One asset as JSON, in the shape the grid uses, so the folder workspace
    // can open the same preview Browse opens instead of a second one.
    Route::get('/files/{mediaFile}', [MediaFileController::class, 'show'])->name('files.show');
    // Rename an asset. The extension stays whatever the bytes are.
    Route::patch('/files/{mediaFile}/rename', [\App\Http\Controllers\FolderWorkspaceController::class, 'renameFile'])
        ->name('files.rename')->middleware(['role:super-admin,department-admin,department-operator', 'permission:manage_lifecycle']);
    Route::get('/files/{mediaFile}/preview', [FileDeliveryController::class, 'preview'])->name('files.preview');
    Route::get('/files/{mediaFile}/thumbnail', [FileDeliveryController::class, 'thumbnail'])->name('files.thumbnail');
    Route::get('/files/{mediaFile}/download', [FileDeliveryController::class, 'download'])->name('files.download');
    Route::get('/files/{mediaFile}/approved-download', [FileDeliveryController::class, 'approvedDownload'])->name('files.approved-download')->middleware('signed');
    Route::post('/files/bulk-download', [FileDeliveryController::class, 'bulkDownload'])->name('files.bulk-download');


    // v03.00 Public / Protected / Private access workflow.
    Route::post('/files/{mediaFile}/access-request', [AccessRequestController::class, 'store'])->name('files.access-request');
    Route::post('/access-requests/bulk', [AccessRequestController::class, 'storeBulk'])->name('access-requests.bulk');
    Route::patch('/access-requests/{accessRequest}', [AccessRequestController::class, 'update'])->name('access-requests.update');
    Route::post('/access-requests/{accessRequest}/resubmit', [AccessRequestController::class, 'resubmit'])->name('access-requests.resubmit');
    Route::patch('/files/{mediaFile}/access-policy', [MediaFileController::class, 'updateAccessPolicy'])
        ->name('files.access-policy')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_policy']);


    // v05.00 immutable version history, archive and Recycle Bin lifecycle.
    // On-demand tag suggestions for one image. Never on upload, never queued. (F08.)
    Route::post('/files/{mediaFile}/ai-tags', [\App\Http\Controllers\AiTaggingController::class, 'suggest'])
        ->name('files.ai-tags')->middleware(['role:super-admin,department-admin,department-operator','permission:ai_tagging']);
    Route::get('/files/{mediaFile}/versions', [MediaLifecycleController::class, 'versions'])->name('files.versions');
    Route::post('/files/{mediaFile}/versions', [MediaLifecycleController::class, 'storeVersion'])
        ->name('files.versions.store')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::post('/files/{mediaFile}/version-chunks', [VersionChunkUploadController::class, 'store'])
        ->name('files.version-chunks.store')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::get('/files/{mediaFile}/version-chunks/{uploadId}/status', [VersionChunkUploadController::class, 'status'])
        ->name('files.version-chunks.status')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::delete('/files/{mediaFile}/version-chunks/{uploadId}', [VersionChunkUploadController::class, 'cancel'])
        ->name('files.version-chunks.cancel')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::post('/files/{mediaFile}/versions/{version}/restore', [MediaLifecycleController::class, 'restoreVersion'])
        ->name('files.versions.restore')->middleware('role:super-admin,department-admin');
    Route::get('/files/{mediaFile}/versions/{version}/download', [MediaLifecycleController::class, 'downloadVersion'])
        ->name('files.versions.download')->middleware('role:super-admin,department-admin,department-operator');
    Route::patch('/files/{mediaFile}/archive', [MediaLifecycleController::class, 'archive'])
        ->name('files.archive')->middleware('role:super-admin,department-admin');
    Route::get('/files/recycle-bin/items', [MediaLifecycleController::class, 'recycleBin'])
        ->name('files.recycle-bin')->middleware('role:super-admin,department-admin');
    Route::post('/files/recycle-bin/{mediaFile}/restore', [MediaLifecycleController::class, 'restoreDeleted'])
        ->name('files.recycle-bin.restore')->middleware('role:super-admin,department-admin');
    Route::delete('/files/recycle-bin/{mediaFile}/permanent', [MediaLifecycleController::class, 'forceDelete'])
        ->name('files.recycle-bin.force-delete')->middleware('role:super-admin');

    // v10.00 integrations, source health and repair workflow.
    Route::get('/integrations/health', [IntegrationHealthController::class, 'index'])->name('integrations.health')->middleware(['role:super-admin,department-admin','page:integrations']);
    Route::post('/integrations/health/run', [IntegrationHealthController::class, 'run'])->name('integrations.health.run')->middleware(['role:super-admin','page:integrations']);
    Route::post('/reference-assets', [MediaSourceController::class, 'createReference'])->name('reference-assets.store')->middleware(['role:super-admin,department-admin,department-operator','permission:upload','page:upload']);
    Route::post('/files/{mediaFile}/sources', [MediaSourceController::class, 'store'])->name('files.sources.store')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::patch('/files/{mediaFile}/sources/{source}', [MediaSourceController::class, 'update'])->name('files.sources.update')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::delete('/files/{mediaFile}/sources/{source}', [MediaSourceController::class, 'destroy'])->name('files.sources.destroy')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::post('/files/{mediaFile}/sources/{source}/check', [MediaSourceController::class, 'check'])->name('files.sources.check');
    Route::get('/files/{mediaFile}/sources/{source}/open', [MediaSourceController::class, 'deliver'])->name('files.sources.open');

    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::patch('/notifications/preferences', [NotificationController::class, 'preferences'])->name('notifications.preferences');

    // v09.00 organization, user lifecycle, access maturity and session controls.
    Route::post('/approval-delegations', [ApprovalDelegationController::class, 'store'])->name('approval-delegations.store')->middleware('role:department-admin');
    Route::delete('/approval-delegations/{approvalDelegation}', [ApprovalDelegationController::class, 'destroy'])->name('approval-delegations.destroy')->middleware('role:super-admin,department-admin');
    Route::get('/sessions', [SessionController::class, 'index'])->name('sessions.index');
    Route::delete('/sessions/others', [SessionController::class, 'destroyOthers'])->name('sessions.others.destroy');
    Route::delete('/sessions/{sessionId}', [SessionController::class, 'destroy'])->name('sessions.destroy');
    Route::delete('/users/{user}/sessions', [SessionController::class, 'destroyUser'])->name('users.sessions.destroy')->middleware('role:super-admin');
    Route::post('/users', [UserController::class, 'store'])->name('users.store')->middleware(['role:super-admin,department-admin','page:settings']);
    // A name typed wrongly on the day the account was made used to stay wrong.
    Route::patch('/users/{user}/profile', [UserController::class, 'updateProfile'])->name('users.profile')->middleware(['role:super-admin','page:settings']);
    Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])->name('users.status')->middleware(['role:super-admin','page:settings']);
    Route::patch('/users/{user}/permission-set', [UserController::class, 'updatePermissionSet'])->name('users.permission-set')->middleware(['role:super-admin','page:settings']);
    Route::post('/users/{user}/temporary-password', [UserController::class, 'temporaryPassword'])->name('users.temporary-password')->middleware(['role:super-admin','page:settings']);
    Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset'])->name('users.password-reset')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::post('/users/password-reset-all', [UserController::class, 'sendPasswordResetAll'])->name('users.password-reset-all')->middleware(['role:super-admin','page:settings']);
    Route::patch('/users/{user}/external-access', [UserController::class, 'updateExternalAccess'])->name('users.external-access')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::get('/users/export/csv', [UserController::class, 'exportCsv'])->name('users.export')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::post('/users/import/csv', [UserController::class, 'importCsv'])->name('users.import')->middleware(['role:super-admin','page:settings']);

    // v15.00 governed role and group management.
    Route::patch('/users/{user}/portal-role', [RoleManagementController::class, 'assign'])->name('users.portal-role')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::post('/user-groups', [UserGroupController::class, 'store'])->name('user-groups.store')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::patch('/user-groups/{userGroup}', [UserGroupController::class, 'update'])->name('user-groups.update')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::post('/user-groups/{userGroup}/members', [UserGroupController::class, 'addMember'])->name('user-groups.members.store')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::delete('/user-groups/{userGroup}/members/{user}', [UserGroupController::class, 'removeMember'])->name('user-groups.members.destroy')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::post('/user-groups/{userGroup}/apply-role', [UserGroupController::class, 'applyRole'])->name('user-groups.apply-role')->middleware(['role:super-admin,department-admin','page:settings']);
    Route::delete('/user-groups/{userGroup}', [UserGroupController::class, 'destroy'])->name('user-groups.destroy')->middleware(['role:super-admin,department-admin','page:settings']);

    // v08.00 role-scoped dashboards/reports and auditable exports.
    Route::get('/reports/summary', [ReportController::class, 'summary'])->name('reports.summary')->middleware('page:reports');
    Route::get('/reports/access', [ReportController::class, 'access'])->name('reports.access')->middleware('page:reports');
    Route::get('/reports/activity', [ReportController::class, 'activity'])->name('reports.activity')->middleware('page:reports');
    Route::get('/reports/notifications', [ReportController::class, 'notifications'])->name('reports.notifications')->middleware(['role:super-admin','page:reports']);
    Route::get('/reports/export/{report}', [ReportController::class, 'export'])->name('reports.export')->middleware('page:reports');
    Route::post('/reports/audit/verify', [ReportController::class, 'verifyAudit'])->name('reports.audit.verify')->middleware(['role:super-admin','page:reports']);


    // v06.00 Search & Discovery: user-owned saved searches, favorites and recent views.
    Route::post('/searches/saved', [SearchDiscoveryController::class, 'save'])->name('searches.saved.store');
    Route::delete('/searches/saved/{savedSearch}', [SearchDiscoveryController::class, 'destroy'])->name('searches.saved.destroy');
    Route::post('/files/{mediaFile}/favorite', [SearchDiscoveryController::class, 'favorite'])->name('files.favorite');
    Route::post('/files/{mediaFile}/recent', [SearchDiscoveryController::class, 'recent'])->name('files.recent');

    // v13.00 information architecture and governed lifecycle.
    Route::post('/folders', [ContentOrganizationController::class, 'folderStore'])->name('folders.store')->middleware('role:super-admin,department-admin');
    Route::patch('/folders/{folder}', [ContentOrganizationController::class, 'folderUpdate'])->name('folders.update')->middleware('role:super-admin,department-admin');
    Route::delete('/folders/{folder}', [ContentOrganizationController::class, 'folderDelete'])->name('folders.destroy')->middleware('role:super-admin,department-admin');
    // Folder workspace: a Windows / Drive style tree over the same folders.
    // Reading the tree and moving assets is open to operators, since both are
    // ordinary librarian work; publishing a folder stays with the admins.
    Route::get('/folders', [\App\Http\Controllers\FolderWorkspaceController::class, 'index'])->name('folders.index');
    Route::post('/folders/move-files', [\App\Http\Controllers\FolderWorkspaceController::class, 'moveFiles'])
        ->name('folders.move-files')->middleware('role:super-admin,department-admin,department-operator');
    // Copy assets into a folder: a second asset, its own id and history.
    Route::post('/folders/copy-files', [\App\Http\Controllers\FolderWorkspaceController::class, 'copyFiles'])
        ->name('folders.copy-files')->middleware('role:super-admin,department-admin,department-operator');
    Route::post('/folders/{folder}/metadata', [\App\Http\Controllers\FolderWorkspaceController::class, 'applyMetadata'])
        ->name('folders.metadata')->middleware('role:super-admin,department-admin,department-operator');
    Route::post('/folders/{folder}/publish', [\App\Http\Controllers\FolderWorkspaceController::class, 'publish'])
        ->name('folders.publish')->middleware('role:super-admin,department-admin');

    // Folder templates (F28): the generator, and duplicating a master tree.
    // Maintaining a template is a Super Admin job; running one is a folder
    // job, so it sits with the other folder-creating routes.
    Route::get('/folders/templates/available', [\App\Http\Controllers\FolderTemplateController::class, 'available'])->name('folders.templates.available');
    Route::post('/folders/templates/{folderTemplate}/preview', [\App\Http\Controllers\FolderTemplateController::class, 'preview'])->name('folders.templates.preview');
    Route::post('/folders/templates/{folderTemplate}/apply', [\App\Http\Controllers\FolderTemplateController::class, 'apply'])
        ->name('folders.templates.apply')->middleware('role:super-admin,department-admin');
    Route::post('/folders/{folder}/duplicate', [\App\Http\Controllers\FolderTemplateController::class, 'duplicateFolder'])
        ->name('folders.duplicate')->middleware('role:super-admin,department-admin');
    Route::patch('/folders/{folder}/context', [\App\Http\Controllers\FolderWorkspaceController::class, 'updateContext'])
        ->name('folders.context')->middleware('role:super-admin,department-admin');

    // Explicit sharing (F26). Who may share is decided in the controller:
    // it is a custody decision, not a role one.
    Route::get('/shares/recipients', [\App\Http\Controllers\MediaShareController::class, 'recipients'])->name('shares.recipients');
    Route::get('/shares/with-me', [\App\Http\Controllers\MediaShareController::class, 'sharedWithMe'])->name('shares.with-me');
    Route::get('/shares/{type}/{id}', [\App\Http\Controllers\MediaShareController::class, 'index'])->whereIn('type', ['file', 'folder'])->name('shares.index');
    Route::post('/shares/{type}/{id}', [\App\Http\Controllers\MediaShareController::class, 'store'])->whereIn('type', ['file', 'folder'])->name('shares.store');
    Route::delete('/shares/{mediaShare}', [\App\Http\Controllers\MediaShareController::class, 'destroy'])->name('shares.destroy');

    // The WebMCP bridge (F40): the same tools, offered to an agent running
    // in the browser, acting as the signed-in person and nobody else.
    Route::get('/webmcp/contract', [\App\Http\Controllers\WebMcpController::class, 'contract'])->name('webmcp.contract');
    Route::post('/webmcp/call', [\App\Http\Controllers\WebMcpController::class, 'call'])->name('webmcp.call');

    // Approved connector scopes (F27). Approving a folder on someone else's
    // Drive is a Super Admin decision; the controller enforces it and audits
    // the approval, every indexing run and the removal.
    Route::get('/settings/connector-scopes', [\App\Http\Controllers\IntegrationScopeController::class, 'index'])->name('scopes.index');
    Route::post('/settings/connector-scopes', [\App\Http\Controllers\IntegrationScopeController::class, 'store'])->name('scopes.store');
    Route::patch('/settings/connector-scopes/{integrationScope}', [\App\Http\Controllers\IntegrationScopeController::class, 'update'])->name('scopes.update');
    Route::delete('/settings/connector-scopes/{integrationScope}', [\App\Http\Controllers\IntegrationScopeController::class, 'destroy'])->name('scopes.destroy');
    Route::post('/settings/connector-scopes/{integrationScope}/reindex', [\App\Http\Controllers\IntegrationScopeController::class, 'reindex'])->name('scopes.reindex');
    Route::get('/connector-scopes/{integrationScope}/browse', [\App\Http\Controllers\IntegrationScopeController::class, 'browse'])->name('scopes.browse');

    // Reference assets and related sources (F43).
    Route::get('/files/{mediaFile}/related-graph', [\App\Http\Controllers\MediaSourceController::class, 'relatedGraph'])->name('files.related-graph');
    Route::get('/sources/broken', [\App\Http\Controllers\MediaSourceController::class, 'brokenSources'])->name('sources.broken');

    // Workspaces (F25). Super Admin only; the controller enforces it.
    Route::get('/settings/workspaces', [\App\Http\Controllers\WorkspaceController::class, 'index'])->name('settings.workspaces.index');
    Route::post('/settings/workspaces', [\App\Http\Controllers\WorkspaceController::class, 'store'])->name('settings.workspaces.store');
    Route::patch('/settings/workspaces/{workspace}', [\App\Http\Controllers\WorkspaceController::class, 'update'])->name('settings.workspaces.update');
    Route::delete('/settings/workspaces/{workspace}', [\App\Http\Controllers\WorkspaceController::class, 'destroy'])->name('settings.workspaces.destroy');
    Route::post('/settings/workspaces/{workspace}/departments', [\App\Http\Controllers\WorkspaceController::class, 'assignDepartment'])->name('settings.workspaces.departments');
    Route::post('/settings/workspaces/{workspace}/members', [\App\Http\Controllers\WorkspaceController::class, 'addMember'])->name('settings.workspaces.members.add');
    Route::delete('/settings/workspaces/{workspace}/members/{user}', [\App\Http\Controllers\WorkspaceController::class, 'removeMember'])->name('settings.workspaces.members.remove');

    Route::get('/settings/folder-templates', [\App\Http\Controllers\FolderTemplateController::class, 'index'])->name('settings.templates.index');
    Route::post('/settings/folder-templates', [\App\Http\Controllers\FolderTemplateController::class, 'store'])->name('settings.templates.store');
    Route::patch('/settings/folder-templates/{folderTemplate}', [\App\Http\Controllers\FolderTemplateController::class, 'update'])->name('settings.templates.update');
    Route::delete('/settings/folder-templates/{folderTemplate}', [\App\Http\Controllers\FolderTemplateController::class, 'destroy'])->name('settings.templates.destroy');

    Route::post('/collections', [ContentOrganizationController::class, 'collectionStore'])->name('collections.store')->middleware('role:super-admin,department-admin');
    Route::patch('/collections/{collection}', [ContentOrganizationController::class, 'collectionUpdate'])->name('collections.update')->middleware('role:super-admin,department-admin');
    Route::delete('/collections/{collection}', [ContentOrganizationController::class, 'collectionDelete'])->name('collections.destroy')->middleware('role:super-admin,department-admin');
    Route::put('/collections/{collection}/items', [ContentOrganizationController::class, 'membership'])->name('collections.items')->middleware('role:super-admin,department-admin');
    Route::put('/files/{mediaFile}/related-assets', [ContentOrganizationController::class, 'related'])->name('files.related-assets')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);
    Route::patch('/files/{mediaFile}/lifecycle', [LifecycleWorkflowController::class, 'transition'])->name('files.lifecycle.transition')->middleware(['role:super-admin,department-admin,department-operator','permission:manage_lifecycle']);

    // Destructive file action is limited to admins.
    Route::delete('/files/bulk-delete', [MediaFileController::class, 'bulkDelete'])
        ->name('files.bulk-delete')->middleware(['role:super-admin,department-admin','permission:delete']);

    // Quick-add of a missing master value from the Batch Upload form (UAT C19).
    // Curation of master data stays on the Super Admin settings screen.
    Route::post('/master-data/quick', [MasterDataController::class, 'quickStore'])
        ->name('master-data.quick-store')->middleware(['role:super-admin,department-admin','permission:upload']);

    // Category administration is limited to Super Admin and Department Admin.
    Route::post('/categories', [CategoryController::class, 'store'])
        ->name('categories.store')->middleware(['role:super-admin,department-admin','permission:manage_categories']);
    Route::put('/categories/{category}', [CategoryController::class, 'update'])
        ->name('categories.update')->middleware(['role:super-admin,department-admin','permission:manage_categories']);
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])
        ->name('categories.destroy')->middleware(['role:super-admin,department-admin','permission:manage_categories']);
    Route::post('/categories/{category}/subcategories', [CategoryController::class, 'storeSubcategory'])
        ->name('subcategories.store')->middleware(['role:super-admin,department-admin','permission:manage_categories']);
    // Sub-category creation where the parent main category is selected inside the form.
    Route::post('/subcategories', [CategoryController::class, 'storeSubcategoryForSelectedParent'])
        ->name('subcategories.store-selected')->middleware(['role:super-admin,department-admin','permission:manage_categories']);
    Route::put('/subcategories/{subcategory}', [CategoryController::class, 'updateSubcategory'])
        ->name('subcategories.update')->middleware(['role:super-admin,department-admin','permission:manage_categories']);
    Route::delete('/subcategories/{subcategory}', [CategoryController::class, 'destroySubcategory'])
        ->name('subcategories.destroy')->middleware(['role:super-admin,department-admin','permission:manage_categories']);

    Route::get('/reports/export/{report}.xlsx', [ImportExportController::class, 'reportXlsx'])->name('reports.export.xlsx')->middleware(['role:super-admin,department-admin','page:reports']);
    Route::get('/scheduled-report-runs/{run}/download', [ScheduledReportController::class, 'download'])->name('scheduled-report-runs.download')->middleware('page:reports');

    // Profile
    Route::post('/organization-units', [OrganizationController::class, 'store'])->name('organization-units.store')->middleware('role:super-admin');
    Route::patch('/organization-units/{organizationUnit}', [OrganizationController::class, 'update'])->name('organization-units.update')->middleware('role:super-admin');
    Route::delete('/organization-units/{organizationUnit}', [OrganizationController::class, 'destroy'])->name('organization-units.destroy')->middleware('role:super-admin');
    Route::post('/permission-sets', [PermissionSetController::class, 'store'])->name('permission-sets.store')->middleware('role:super-admin');
    Route::patch('/permission-sets/{permissionSet}', [PermissionSetController::class, 'update'])->name('permission-sets.update')->middleware('role:super-admin');
    Route::delete('/permission-sets/{permissionSet}', [PermissionSetController::class, 'destroy'])->name('permission-sets.destroy')->middleware('role:super-admin');
    Route::patch('/settings/security-auth', [SecuritySettingsController::class, 'update'])->name('settings.security-auth')->middleware(['page:settings','settings:security']);
    Route::patch('/settings/access-maturity', [SecuritySettingsController::class, 'updateAccess'])->name('settings.access-maturity')->middleware(['page:settings','settings:security']);

    Route::get('/profile', [ProfileController::class, 'show'])->name('profile');
    Route::patch('/profile', [ProfileController::class, 'updateInfo'])->name('profile.update');
    Route::patch('/profile/language', [ProfileController::class, 'updateLanguage'])->name('profile.language');
    Route::patch('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    // The administration console. Role, department and account administration
    // stay Super Admin only - a role able to edit those could grant itself the
    // rest. Every other route states the Settings section it belongs to, and a
    // Super Admin decides per role who reaches it. (Review F05.)
    Route::middleware('page:settings')->group(function () {
        Route::patch('/users/{user}/role', [UserController::class, 'updateRole'])
            ->name('users.update-role')->middleware('role:super-admin');
        Route::patch('/users/{user}/department', [UserController::class, 'updateDepartment'])
            ->name('users.update-department')->middleware('role:super-admin');
        Route::post('/portal-roles', [RoleManagementController::class, 'store'])->name('portal-roles.store')->middleware('role:super-admin');
        Route::patch('/portal-roles/{portalRole}', [RoleManagementController::class, 'update'])->name('portal-roles.update')->middleware('role:super-admin');
        Route::delete('/portal-roles/{portalRole}', [RoleManagementController::class, 'destroy'])->name('portal-roles.destroy')->middleware('role:super-admin');

        Route::post('/departments', [DepartmentController::class, 'store'])
            ->name('departments.store')->middleware('role:super-admin');
        Route::patch('/departments/{department}', [DepartmentController::class, 'update'])
            ->name('departments.update')->middleware('role:super-admin');
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])
            ->name('departments.destroy')->middleware('role:super-admin');

        Route::patch('/settings/appearance/fonts', [AppearanceSettingsController::class, 'update'])->name('settings.fonts.update')->middleware('settings:fonts');
        Route::post('/settings/fonts/upload', [FontController::class, 'upload'])->name('settings.fonts.upload')->middleware('settings:fonts');
        Route::patch('/settings/fonts/{fontFamily}/status', [FontController::class, 'setStatus'])->name('settings.fonts.status')->middleware('settings:fonts');
        Route::delete('/settings/fonts/{fontFamily}', [FontController::class, 'destroy'])->name('settings.fonts.destroy')->middleware('settings:fonts');
        Route::patch('/settings/search', [SearchSettingsController::class, 'update'])->name('settings.search.update')->middleware('settings:search');
        Route::post('/settings/search/sync', [SearchSettingsController::class, 'sync'])->name('settings.search.sync')->middleware('settings:search');
        // The optional AI mode keeps its own endpoint so that saving it cannot
        // disturb the native search configuration. (Review F07.)
        Route::patch('/settings/search/ai', [AiSearchSettingsController::class, 'update'])->name('settings.search.ai.update')->middleware('settings:search');
        Route::post('/settings/search/ai/test', [AiSearchSettingsController::class, 'test'])->name('settings.search.ai.test')->middleware('settings:search');
        // Whichever AI services the organisation has chosen. Nothing is built
        // in: a provider is a URL, a model and a way of authorising, added by
        // an administrator. Signing in happens in the provider's own page, so
        // the portal never handles a password. (Review F09, F10.)
        Route::get('/settings/ai/providers', [\App\Http\Controllers\AiProviderController::class, 'index'])->name('settings.ai.providers');
        Route::post('/settings/ai/providers', [\App\Http\Controllers\AiProviderController::class, 'store'])->name('settings.ai.providers.store');
        Route::patch('/settings/ai/providers/{aiProvider}', [\App\Http\Controllers\AiProviderController::class, 'update'])->name('settings.ai.providers.update');
        Route::delete('/settings/ai/providers/{aiProvider}', [\App\Http\Controllers\AiProviderController::class, 'destroy'])->name('settings.ai.providers.destroy');
        Route::post('/settings/ai/providers/{aiProvider}/test', [\App\Http\Controllers\AiProviderController::class, 'test'])->name('settings.ai.providers.test');
        Route::post('/settings/ai/providers/{aiProvider}/connect', [\App\Http\Controllers\AiProviderController::class, 'connect'])->name('settings.ai.providers.connect');
        Route::delete('/settings/ai/providers/{aiProvider}/connect', [\App\Http\Controllers\AiProviderController::class, 'disconnect'])->name('settings.ai.providers.disconnect');
        // The provider redirects the browser back here after consent. A GET,
        // because that is what an OAuth provider sends.
        Route::get('/settings/ai/callback', [\App\Http\Controllers\AiProviderController::class, 'callback'])->name('settings.ai.providers.callback');

        // MCP access tokens. A person manages their own; a Super Admin may
        // issue one for someone else and revoke anyone's. (Review F06.)
        Route::get('/settings/mcp/tokens', [\App\Http\Controllers\McpTokenController::class, 'index'])->name('settings.mcp.tokens');
        Route::post('/settings/mcp/tokens', [\App\Http\Controllers\McpTokenController::class, 'store'])->name('settings.mcp.tokens.store');
        Route::delete('/settings/mcp/tokens/{mcpToken}', [\App\Http\Controllers\McpTokenController::class, 'destroy'])->name('settings.mcp.tokens.destroy');
        Route::patch('/settings/tagging/ai', [\App\Http\Controllers\AiTaggingController::class, 'update'])->name('settings.tagging.ai.update')->middleware('settings:metadata');
        Route::post('/settings/master-data', [MasterDataController::class, 'store'])->name('settings.master-data.store')->middleware('settings:metadata');
        Route::patch('/settings/master-data/{masterDataValue}', [MasterDataController::class, 'update'])->name('settings.master-data.update')->middleware('settings:metadata');
        Route::delete('/settings/master-data/{masterDataValue}', [MasterDataController::class, 'destroy'])->name('settings.master-data.destroy')->middleware('settings:metadata');
        Route::patch('/settings/metadata', [MetadataSettingsController::class, 'update'])->name('settings.metadata.update')->middleware('settings:metadata');
        // Administrator-defined metadata fields. (Review F09b.)
        Route::post('/settings/metadata/fields', [\App\Http\Controllers\MetadataFieldController::class, 'store'])->name('settings.metadata.fields.store')->middleware('settings:metadata');
        Route::patch('/settings/metadata/fields/{metadataField}', [\App\Http\Controllers\MetadataFieldController::class, 'update'])->name('settings.metadata.fields.update')->middleware('settings:metadata');
        Route::delete('/settings/metadata/fields/{metadataField}', [\App\Http\Controllers\MetadataFieldController::class, 'destroy'])->name('settings.metadata.fields.destroy')->middleware('settings:metadata');
        Route::patch('/settings/notifications', [NotificationSettingsController::class, 'update'])->name('settings.notifications.update')->middleware('settings:notifications');
        Route::patch('/settings/notifications/escalation', [NotificationSettingsController::class, 'updateEscalation'])->name('settings.notifications.escalation')->middleware('settings:notifications');
        Route::patch('/settings/upload', [UploadSettingsController::class, 'update'])->name('settings.upload.update')->middleware('settings:upload');
        Route::post('/settings/notifications/test', [NotificationSettingsController::class, 'test'])->name('settings.notifications.test')->middleware('settings:notifications');
        Route::post('/settings/integrations', [IntegrationController::class, 'store'])->name('settings.integrations.store')->middleware('settings:integrations');
        Route::patch('/settings/integrations/{integrationConnection}', [IntegrationController::class, 'update'])->name('settings.integrations.update')->middleware('settings:integrations');
        Route::delete('/settings/integrations/{integrationConnection}', [IntegrationController::class, 'destroy'])->name('settings.integrations.destroy')->middleware('settings:integrations');
        Route::post('/settings/integrations/{integrationConnection}/check', [IntegrationController::class, 'check'])->name('settings.integrations.check')->middleware('settings:integrations');
        Route::patch('/settings/backups', [BackupController::class, 'updateSettings'])->name('settings.backups.update')->middleware('settings:backup');
        Route::post('/settings/backups/create', [BackupController::class, 'create'])->name('settings.backups.create')->middleware('settings:backup');
        Route::post('/settings/backups/{backupRun}/verify', [BackupController::class, 'verify'])->name('settings.backups.verify')->middleware('settings:backup');
        Route::post('/settings/backups/{backupRun}/restore-verification', [BackupController::class, 'restoreVerification'])->name('settings.backups.restore-verification')->middleware('settings:backup');
        Route::get('/settings/backups/{backupRun}/download', [BackupController::class, 'download'])->name('settings.backups.download')->middleware('settings:backup,view');
        Route::post('/settings/backups/prune', [BackupController::class, 'prune'])->name('settings.backups.prune')->middleware('settings:backup');
        // v12.x UAT + Go-Live Readiness control center.
        Route::post('/settings/readiness/run', [ReadinessController::class, 'run'])->name('settings.readiness.run')->middleware('settings:readiness');
        Route::patch('/settings/readiness/uat/{uatCase}', [ReadinessController::class, 'updateUat'])->name('settings.readiness.uat.update')->middleware('settings:readiness');
        Route::post('/settings/readiness/uat/{uatCase}/approve', [ReadinessController::class, 'approveUat'])->name('settings.readiness.uat.approve')->middleware('settings:readiness');
        Route::patch('/settings/readiness/go-live', [ReadinessController::class, 'updateSettings'])->name('settings.readiness.go-live.update')->middleware('settings:readiness');
        Route::patch('/settings/readiness/dependencies', [ReadinessController::class, 'updateDependencies'])->name('settings.readiness.dependencies.update')->middleware('settings:readiness');
        Route::post('/settings/readiness/review', [ReadinessController::class, 'review'])->name('settings.readiness.review')->middleware('settings:readiness');
        Route::get('/settings/readiness/export.csv', [ReadinessController::class, 'export'])->name('settings.readiness.export')->middleware('settings:readiness,view');
        Route::patch('/settings/feature-completion', [FeatureCompletionSettingsController::class, 'update'])->name('settings.feature-completion.update')->middleware('settings:completion|guide|system');
        Route::post('/settings/branding/logo', [FeatureCompletionSettingsController::class, 'logo'])->name('settings.branding.logo')->middleware('settings:completion|system');
        Route::delete('/settings/branding/logo', [FeatureCompletionSettingsController::class, 'resetLogo'])->name('settings.branding.logo.reset')->middleware('settings:completion|system');
        Route::get('/users/export.xlsx', [ImportExportController::class, 'usersExport'])->name('users.export.xlsx')->middleware('settings:users,view');
        Route::post('/users/import.xlsx', [ImportExportController::class, 'usersImport'])->name('users.import.xlsx')->middleware('settings:users');
        Route::get('/scheduled-reports', [ScheduledReportController::class, 'index'])->name('scheduled-reports.index')->middleware('role:super-admin');
        Route::post('/scheduled-reports', [ScheduledReportController::class, 'store'])->name('scheduled-reports.store')->middleware('role:super-admin');
        Route::patch('/scheduled-reports/{scheduledReport}', [ScheduledReportController::class, 'update'])->name('scheduled-reports.update')->middleware('role:super-admin');
        Route::delete('/scheduled-reports/{scheduledReport}', [ScheduledReportController::class, 'destroy'])->name('scheduled-reports.destroy')->middleware('role:super-admin');
        Route::post('/scheduled-reports/{scheduledReport}/run', [ScheduledReportController::class, 'run'])->name('scheduled-reports.run')->middleware('role:super-admin');

    });
});
