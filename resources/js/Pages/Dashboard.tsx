import { lazy, Suspense, useRef, useState } from 'react';
import { router, Deferred } from '@inertiajs/react';
import AppLayout from '../Layouts/AppLayout';
import BrowsePanel, { BrowsePanelSkeleton } from '../Components/panels/BrowsePanel';
import FoldersPanel from '../Components/panels/FoldersPanel';
import AccessPanel from '../Components/panels/AccessPanel';
import SettingsPanel from '../Components/panels/SettingsPanel';
import NotificationsPanel from '../Components/panels/NotificationsPanel';
import ReportsPanel from '../Components/panels/ReportsPanel';
import IntegrationsPanel from '../Components/panels/IntegrationsPanel';
import UserGuidePanel from '../Components/panels/UserGuidePanel';
import FloatingActionBar from '../Components/ui/FloatingActionBar';
import FolderUploadTray, { type TrayHandle } from '../Components/media/FolderUploadTray';
import Toast from '../Components/ui/Toast';
import PanelErrorBoundary from '../Components/ui/PanelErrorBoundary';
import ModalErrorBoundary from '../Components/ui/ModalErrorBoundary';
import type { AccessLevel, AccessPolicy, DashboardProps, MediaFile, SavedSearch, ToastItem, UserRole } from '../types';

const PreviewModal=lazy(()=>import('../Components/modals/PreviewModal'));
const CategoryModal=lazy(()=>import('../Components/modals/CategoryModal'));
type CategoryModalMode='add-category'|'add-subcategory'|'edit-category'|'edit-subcategory';
type CategoryModalState={mode:CategoryModalMode;categoryId?:number|null;subcategoryId?:number|null};
const BulkEditModal=lazy(()=>import('../Components/modals/BulkEditModal'));
const ImageViewer=lazy(()=>import('../Components/modals/ImageViewer'));
const UploadDestinationModal=lazy(()=>import('../Components/modals/UploadDestinationModal'));
type ActiveTab='browse-panel'|'folders-panel'|'access-panel'|'settings-panel'|'notifications-panel'|'reports-panel'|'integrations-panel'|'guide-panel';
type PanelSlug='browse'|'folders'|'access'|'settings'|'notifications'|'reports'|'integrations'|'guide';
// Since v19.20 the portal opens on the folder workspace: one navigation,
// one tree, one set of breadcrumbs. Browse is where a search lands, not a
// place you go. An old ?panel= link that names no known slug falls through
// to it. (Review F02.)
const PANEL_TO_TAB:Record<PanelSlug,ActiveTab>={browse:'browse-panel',folders:'folders-panel',access:'access-panel',settings:'settings-panel',notifications:'notifications-panel',reports:'reports-panel',integrations:'integrations-panel',guide:'guide-panel'};
const TAB_TO_PANEL:Record<ActiveTab,PanelSlug>={
 'browse-panel':'browse','folders-panel':'folders','access-panel':'access','settings-panel':'settings','notifications-panel':'notifications','reports-panel':'reports','integrations-panel':'integrations','guide-panel':'guide'
};
const activeTabFromPanel=(panel?:string):ActiveTab=>PANEL_TO_TAB[(Object.hasOwn(PANEL_TO_TAB,panel||'')?panel:'folders') as PanelSlug];
const csrf=()=>document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')||'';

async function jsonRequest(url:string,method:string,body:Record<string,unknown>={}){
 const r=await fetch(url,{method,headers:{'X-CSRF-TOKEN':csrf(),'Content-Type':'application/json','Accept':'application/json'},body:method==='GET'?undefined:JSON.stringify(body)});
 const data=await r.json().catch(()=>({}));if(!r.ok)throw new Error(data.message||`HTTP ${r.status}`);return data;
}

export default function Dashboard({categories,departments,appVersion,files,users,departmentStorage,visibilityRoles,organizationUnits,permissionSets,portalRoles,userGroups,pageAccess,networkPolicySummary,approvalDelegations,securityAuthSettings,accessMaturitySettings,filterOwners,savedSearches,quickViewCounts,fontFamilies,appearanceSettings,searchSettings,aiSearch,aiSearchSettings,aiTagging,aiTaggingSettings,metadataFields,mcpToolCount,masterData,metadataSettings,notificationSettings,notificationPreferences,notificationEscalation,uploadSettings,integrationConnections,sourceConnections,integrationHealthSummary,backupSettings,backupRuns,restoreVerifications,backupStatus,readinessData,featureCompletionSettings,userGuideAccess,stats,currentUser,simulatedRole,filters,accessRequests,notifications,unreadNotifications}:DashboardProps){
 const requestedTab=activeTabFromPanel(filters.panel);
 const defaultSimPages=simulatedRole==='viewer'?{browse:true,upload:false,access:true,reports:true,integrations:false,guide:true,settings:false}:simulatedRole==='department-operator'?{browse:true,upload:true,access:true,reports:true,integrations:false,guide:true,settings:false}:simulatedRole==='department-admin'?{browse:true,upload:true,access:true,reports:true,integrations:true,guide:true,settings:true}:pageAccess;
 const effectivePageAccess=currentUser.role==='super-admin'&&simulatedRole!=='super-admin'?defaultSimPages:pageAccess;
 const tabPage:Partial<Record<ActiveTab,string>>={'browse-panel':'browse','folders-panel':'browse','access-panel':'access','reports-panel':'reports','integrations-panel':'integrations','guide-panel':'guide','settings-panel':'settings'};
 const requestedPage=tabPage[requestedTab];
 const activeTab=(requestedTab==='guide-panel'&&!userGuideAccess.can_view)||(requestedPage&&!effectivePageAccess[requestedPage as keyof typeof effectivePageAccess])?'folders-panel':requestedTab;
 const [selectedFiles,setSelectedFiles]=useState<Set<number>>(new Set()),[previewFile,setPreviewFile]=useState<MediaFile|null>(null),[viewerFile,setViewerFile]=useState<MediaFile|null>(null),[showBulkEdit,setShowBulkEdit]=useState(false),[categoryModal,setCategoryModal]=useState<CategoryModalState|null>(null),[toasts,setToasts]=useState<ToastItem[]>([]);
 // One upload queue for the whole portal: the folder workspace and the two
 // actions on Browse both hand their batches to this tray. (Review F04.)
 const trayRef=useRef<TrayHandle|null>(null);
 const [uploadMode,setUploadMode]=useState<'files'|'folder'|null>(null);
 const [uploadsFinished,setUploadsFinished]=useState(0);
 const toast=(message:string,type:'success'|'error')=>{const id=crypto.randomUUID();setToasts(x=>[...x,{id,message,type}]);setTimeout(()=>setToasts(x=>x.filter(t=>t.id!==id)),4000)};
 const canUpload=simulatedRole!=='viewer'&&Boolean(effectivePageAccess.upload),canDelete=['super-admin','department-admin'].includes(simulatedRole),canBulkEdit=['super-admin','department-admin','department-operator'].includes(simulatedRole),canManageRoles=simulatedRole==='super-admin',canConfigCategories=['super-admin','department-admin'].includes(simulatedRole),canManageDepartments=simulatedRole==='super-admin',canViewAccess=Boolean(effectivePageAccess.access),canViewReports=Boolean(effectivePageAccess.reports),canViewIntegrations=['super-admin','department-admin'].includes(simulatedRole)&&Boolean(effectivePageAccess.integrations),canViewUserGuide=userGuideAccess.can_view&&Boolean(effectivePageAccess.guide),canViewSettings=['super-admin','department-admin'].includes(simulatedRole)&&Boolean(effectivePageAccess.settings);
 const roleChange=(role:UserRole)=>router.post('/simulate-role',{role},{preserveState:true,onSuccess:()=>toast(`Switched to ${role} view`,'success'),onError:()=>toast('Failed to switch role','error')});
 /**
  * Every tab names its panel, Browse included. It used to leave Browse's panel
  * off because an empty panel meant Browse; since v19.20 an empty panel means
  * the folder workspace, so leaving it off would send Browse back to Folders
  * and the nav entry would do nothing.
  */
 const switchTab=(tab:ActiveTab)=>{router.get('/',{...filters,panel:TAB_TO_PANEL[tab]},{preserveState:true,preserveScroll:true,only:['filters']});};
 // `panel` used to be cleared on every filter change, because Browse was
 // where an empty panel landed. Since v19.20 that is the folder workspace,
 // so a filter change has to stay where it is and only an explicit panel
 // moves you. (Review F02.)
 const go=(next:Record<string,unknown>,only=['files','filters','stats'] as string[])=>router.get('/',{...filters,...next,panel:(('panel' in next?next.panel:filters.panel) as string|undefined)??undefined,page:1},{preserveState:true,preserveScroll:true,only});
 const fileList=files?.data??[];
 const toggle=(id:number)=>setSelectedFiles(x=>{const n=new Set(x);n.has(id)?n.delete(id):n.add(id);return n});
 const selectAll=()=>setSelectedFiles(selectedFiles.size===fileList.length?new Set():new Set(fileList.map(f=>f.id)));
 const handleDelete=(fileId?:number)=>{const ids=fileId?[fileId]:Array.from(selectedFiles);if(!ids.length||!confirm(`Move ${ids.length} file(s) to Recycle Bin? Files can be restored later.`))return;router.delete('/files/bulk-delete',{data:{ids},preserveState:true,onSuccess:()=>{setSelectedFiles(new Set());setPreviewFile(null);toast('Files moved to Recycle Bin','success')},onError:()=>toast('Delete failed','error')})};
 const handleDownload=(id:number)=>{const f=(previewFile?.id===id?previewFile:fileList.find(x=>x.id===id));if(!f?.can_download)return toast('Download is not permitted with your current access.','error');const url=f.temporary_download_url||f.download_url;if(!url)return toast('Download URL unavailable','error');window.location.href=url};
 /**
  * One selected file downloads directly as itself; several are zipped. Wrapping a
  * single asset in a ZIP just to unpack it again is friction nobody asked for.
  */
 const handleDownloadSelected=()=>{
  if(!selectedFiles.size)return;
  const selected=fileList.filter(f=>selectedFiles.has(f.id));
  const blocked=selected.filter(f=>!f.can_download);
  if(blocked.length)return toast(`${blocked.length} selected file(s) are not downloadable with your current access.`,'error');
  if(selected.length===1){handleDownload(selected[0].id);return}
  const form=document.createElement('form');form.method='POST';form.action='/files/bulk-download';form.style.display='none';
  const token=document.createElement('input');token.type='hidden';token.name='_token';token.value=csrf();form.appendChild(token);
  selected.forEach(f=>{const input=document.createElement('input');input.type='hidden';input.name='ids[]';input.value=String(f.id);form.appendChild(input)});
  document.body.appendChild(form);form.submit();form.remove();
  toast(`Preparing a ZIP of ${selected.length} files.`,'success');
 };
 const openCategoryModal=(state:CategoryModalState)=>setCategoryModal(state);
 const requestAccess=async(file:MediaFile,reason:string,level:AccessLevel)=>{try{await jsonRequest(`/files/${file.id}/access-request`,'POST',{reason,access_level:level});toast('Access request submitted.','success');setPreviewFile(null);router.reload({only:['files','accessRequests','notifications','unreadNotifications']});return true}catch(e){toast(e instanceof Error?e.message:'Access request failed.','error');return false}};
 const updatePolicy=async(file:MediaFile,policy:AccessPolicy,downloadAllowed:boolean)=>{try{await jsonRequest(`/files/${file.id}/access-policy`,'PATCH',{access_policy:policy,download_allowed:downloadAllowed});toast('Access policy updated.','success');setPreviewFile(null);router.reload({only:['files','stats','accessRequests']});return true}catch(e){toast(e instanceof Error?e.message:'Could not update access policy.','error');return false}};
 /** Opening a picture still counts as viewing it, so recent history is recorded. */
 const openImage=async(file:MediaFile)=>{setViewerFile(file);try{await jsonRequest(`/files/${file.id}/recent`,'POST');router.reload({only:['quickViewCounts']})}catch{/* viewing must not fail because recent-history recording failed */}};
 const openPreview=async(file:MediaFile)=>{setPreviewFile(file);try{await jsonRequest(`/files/${file.id}/recent`,'POST');router.reload({only:['quickViewCounts']})}catch{/* viewing must not fail because recent-history recording failed */}};
 /**
  * The folder workspace has only a light shape of each file, so it asks for
  * the asset by id and opens the preview this page already owns. One preview
  * in the portal, not two. (Reported 28 November 2026: a file in the folder
  * view could not be opened at all.)
  */
 const openFileById=async(id:number)=>{try{const r=await jsonRequest(`/files/${id}`,'GET');await openPreview(r.file as MediaFile)}catch(e){toast(e instanceof Error?e.message:'Could not open that file.','error')}};
 const toggleFavorite=async(file:MediaFile)=>{try{const r=await jsonRequest(`/files/${file.id}/favorite`,'POST');toast(r.favorite?'Added to favorites':'Removed from favorites','success');router.reload({only:['files','quickViewCounts']})}catch(e){toast(e instanceof Error?e.message:'Could not update favorite','error')}};
 const saveSearch=async(name:string)=>{const payload={...filters};delete (payload as Record<string,unknown>).page;try{await jsonRequest('/searches/saved','POST',{name,filters:payload});toast(`Saved search “${name}”`,'success');router.reload({only:['savedSearches']})}catch(e){toast(e instanceof Error?e.message:'Could not save search','error')}};
 const applySavedSearch=(saved:SavedSearch)=>router.get('/',{...saved.filters,panel:undefined,page:1},{preserveState:true,preserveScroll:true});
 const deleteSavedSearch=async(saved:SavedSearch)=>{if(!confirm(`Delete saved search “${saved.name}”?`))return;try{await jsonRequest(`/searches/saved/${saved.id}`,'DELETE');toast('Saved search deleted','success');router.reload({only:['savedSearches']})}catch(e){toast(e instanceof Error?e.message:'Could not delete saved search','error')}};

 return <><AppLayout activeTab={activeTab} onTabSwitch={switchTab} simulatedRole={simulatedRole} currentUser={currentUser} onRoleChange={roleChange} initialSearch={filters.search||''} onSearch={q=>go({search:q||undefined,panel:q?'browse':'folders',sort:q&&searchSettings.best_match_sort?'best':filters.sort})} canUpload={canUpload} canManageRoles={canManageRoles} canViewAccess={canViewAccess} canViewReports={canViewReports} canViewSettings={canViewSettings} canViewIntegrations={canViewIntegrations} canViewUserGuide={canViewUserGuide} searchSettings={searchSettings} notifications={notifications} unreadNotifications={unreadNotifications}>
  <PanelErrorBoundary panelName="Browse Files" resetKey={activeTab}><Deferred data={['files','stats']} fallback={<BrowsePanelSkeleton active={activeTab==='browse-panel'}/>}><BrowsePanel active={activeTab==='browse-panel'} categories={categories} aiSearch={aiSearch??{available:false,requested:false,used:false,terms:[],note:null}} canUpload={canUpload} onUploadFrom={m=>setUploadMode(m)} files={files??{data:[],current_page:1,last_page:1,per_page:24,total:0,from:null,to:null}} stats={stats??{total_files:0,total_size:0,by_type:{video:0,image:0,audio:0,document:0}}} filters={filters} departments={departments} currentUser={currentUser} filterOwners={filterOwners} masterData={masterData} metadataSettings={metadataSettings} savedSearches={savedSearches} quickViewCounts={quickViewCounts} searchSettings={searchSettings} simulatedRole={simulatedRole} selectedFiles={selectedFiles} onFilterType={type=>go({type:type==='all'?undefined:type})} onFilterChange={next=>go(next,['files','filters','stats','filterOwners','quickViewCounts'])} onSort={sort=>router.get('/',{...filters,sort},{preserveState:true,preserveScroll:true,only:['files','filters']})} onSelectAll={selectAll} onToggleSelect={toggle} onToggleFavorite={toggleFavorite} onOpenPreview={openPreview} onDownload={f=>handleDownload(f.id)} onOpenImage={openImage} onPageChange={page=>router.get('/',{...filters,page},{preserveState:true,preserveScroll:true,only:['files','filters']})} onSaveSearch={saveSearch} onApplySavedSearch={applySavedSearch} onDeleteSavedSearch={deleteSavedSearch}/></Deferred></PanelErrorBoundary>
  {activeTab==='folders-panel'&&<PanelErrorBoundary panelName="Folders" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><FoldersPanel active metadataFields={metadataFields??[]} aiTagging={aiTagging??{available:false,permitted:false,supported_extensions:[]}} onUpload={(files,folderId)=>trayRef.current?.enqueue(files,folderId)} onOpenFile={openFileById} uploadsFinished={uploadsFinished} currentUser={currentUser} categories={categories} masterData={masterData} metadataSettings={metadataSettings} uploadSettings={uploadSettings} visibilityRoles={visibilityRoles} canUpload={canUpload} onSuccess={m=>toast(m,'success')} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
  {activeTab==='access-panel'&&canViewAccess&&<PanelErrorBoundary panelName="Access Requests" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><AccessPanel active users={users} departments={departments} organizationUnits={organizationUnits} permissionSets={permissionSets} approvalDelegations={approvalDelegations} categories={categories} masterData={masterData} accessMaturitySettings={accessMaturitySettings} accessRequests={accessRequests} simulatedRole={simulatedRole} currentUser={currentUser} onSuccess={m=>toast(m,'success')} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
  {activeTab==='notifications-panel'&&<PanelErrorBoundary panelName="Notifications" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><NotificationsPanel active notifications={notifications} unread={unreadNotifications} preferences={notificationPreferences} onSuccess={m=>toast(m,'success')} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
  {activeTab==='reports-panel'&&canViewReports&&<PanelErrorBoundary panelName="Dashboards & Reports" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><ReportsPanel active role={currentUser.role} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
  {activeTab==='integrations-panel'&&canViewIntegrations&&<PanelErrorBoundary panelName="Integrations & Health" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><IntegrationsPanel active role={currentUser.role} summary={integrationHealthSummary} categories={categories} departments={departments} masterData={masterData} metadataSettings={metadataSettings} onSuccess={m=>toast(m,'success')} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
  {activeTab==='guide-panel'&&canViewUserGuide&&<PanelErrorBoundary panelName="User Guide Manual" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><UserGuidePanel active access={userGuideAccess} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
  {activeTab==='settings-panel'&&canViewSettings&&<PanelErrorBoundary panelName="Settings" resetKey={activeTab} onReturn={()=>switchTab('browse-panel')}><SettingsPanel active mcpToolCount={mcpToolCount??0} metadataFields={metadataFields??[]} aiTaggingSettings={aiTaggingSettings??{enabled:false,endpoint:'',model:'',timeout_seconds:20,max_tags:8,instructions:''}} aiSearchSettings={aiSearchSettings??{enabled:false,endpoint:'',model:'',timeout_seconds:6,max_terms:6,instructions:''}} categories={categories} departments={departments} users={users} departmentStorage={departmentStorage} currentUser={currentUser} organizationUnits={organizationUnits} portalRoles={portalRoles} userGroups={userGroups} networkPolicySummary={networkPolicySummary} appVersion={appVersion} stats={stats} simulatedRole={simulatedRole} canConfigCategories={canConfigCategories} canManageDepartments={canManageDepartments} fontFamilies={fontFamilies} appearanceSettings={appearanceSettings} searchSettings={searchSettings} masterData={masterData} metadataSettings={metadataSettings} notificationSettings={notificationSettings} notificationEscalation={notificationEscalation} uploadSettings={uploadSettings} securityAuthSettings={securityAuthSettings} accessMaturitySettings={accessMaturitySettings} backupSettings={backupSettings} backupRuns={backupRuns} restoreVerifications={restoreVerifications} backupStatus={backupStatus} readinessData={readinessData} featureCompletionSettings={featureCompletionSettings||{}} onCategoryModal={openCategoryModal} onSuccess={m=>toast(m,'success')} onError={m=>toast(m,'error')}/></PanelErrorBoundary>}
 </AppLayout>
 {viewerFile&&<Suspense fallback={null}><ModalErrorBoundary titleKey="modal.image" onClose={()=>setViewerFile(null)}><ImageViewer file={viewerFile} onClose={()=>setViewerFile(null)} onDownload={handleDownload}/></ModalErrorBoundary></Suspense>}
 {previewFile&&<Suspense fallback={null}><ModalErrorBoundary titleKey="modal.preview" onClose={()=>setPreviewFile(null)}><PreviewModal file={previewFile} categories={categories} canDelete={canDelete} uploadSettings={uploadSettings} sourceConnections={sourceConnections} lifecycleSettings={(featureCompletionSettings?.lifecycle||{}) as {transitions?:Record<string,string[]>}} onClose={()=>setPreviewFile(null)} onDownload={()=>handleDownload(previewFile.id)} onDelete={()=>handleDelete(previewFile.id)} onRequestAccess={requestAccess} onUpdatePolicy={updatePolicy} onLifecycleChanged={()=>{setPreviewFile(null);router.reload({only:['files','stats']})}}/></ModalErrorBoundary></Suspense>}
 {categoryModal&&<Suspense fallback={null}><ModalErrorBoundary titleKey="modal.category" onClose={()=>setCategoryModal(null)}><CategoryModal mode={categoryModal.mode} categoryId={categoryModal.categoryId} subcategoryId={categoryModal.subcategoryId} categories={categories} onClose={()=>setCategoryModal(null)} onSuccess={m=>{setCategoryModal(null);toast(m,'success');router.reload({only:['categories']})}} onError={m=>toast(m,'error')}/></ModalErrorBoundary></Suspense>}
 {showBulkEdit&&<Suspense fallback={null}><ModalErrorBoundary titleKey="actionbar.bulk_edit" onClose={()=>setShowBulkEdit(false)}><BulkEditModal ids={Array.from(selectedFiles)} categories={categories} departments={departments} masterData={masterData} role={simulatedRole} onClose={()=>setShowBulkEdit(false)} onSuccess={m=>{toast(m,'success');setSelectedFiles(new Set());router.reload({only:['files','stats','categories','filterOwners']})}} onError={m=>toast(m,'error')}/></ModalErrorBoundary></Suspense>}
 {uploadMode&&<Suspense fallback={null}><ModalErrorBoundary titleKey="upload.files_action" onClose={()=>setUploadMode(null)}><UploadDestinationModal mode={uploadMode} onClose={()=>setUploadMode(null)} onError={m=>toast(m,'error')} onChosen={(files,folderId,message)=>{trayRef.current?.enqueue(files,folderId);toast(message,'success');}}/></ModalErrorBoundary></Suspense>}
 <FolderUploadTray ref={trayRef} uploadSettings={uploadSettings} onFinished={m=>{toast(m,'success');setUploadsFinished(n=>n+1);router.reload({only:['files','stats','quickViewCounts']})}} onError={m=>toast(m,'error')}/>
 {selectedFiles.size>0&&<FloatingActionBar selectedCount={selectedFiles.size} canDelete={canDelete} canBulkEdit={canBulkEdit} onBulkEdit={()=>setShowBulkEdit(true)} onDownload={handleDownloadSelected} onDelete={()=>handleDelete()} onClear={()=>setSelectedFiles(new Set())}/>}<Toast toasts={toasts} onRemove={id=>setToasts(x=>x.filter(t=>t.id!==id))}/></>;
}
