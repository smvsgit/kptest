import { useEffect, useMemo, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Building2, FolderTree, GitBranch, Info, Pencil, PieChart, Plus, Trash2, X, Type, Search, Upload, RotateCcw, BookOpen, Database, Languages, Sparkles, SlidersHorizontal, Bell, Send, LockKeyhole, DatabaseBackup, ShieldCheck, UserCog } from 'lucide-react';
import { Chart, ArcElement, Tooltip, Legend } from 'chart.js';
import { Doughnut } from 'react-chartjs-2';
import type { MetadataFieldDefinition, AiTaggingSettings, AiSearchSettings, AppVersion, Category, Department, User, Stats, FontAssignments, FontFamily, SearchSettings, MasterDataMap, MasterDataType, MetadataSettings, NotificationChannelSettings, NotificationEscalationSettings, RecycleBinItem, UploadSettings, SecurityAuthSettings, AccessMaturitySettings, BackupSettings, BackupRunRow, RestoreVerificationRow, BackupStatusSummary, ReadinessData, OrganizationUnit, PortalRole, UserGroup, NetworkPolicySummary, DepartmentStorage } from '../../types';
import AiProvidersPanel from './AiProvidersPanel';
import FolderTemplatesPanel from './FolderTemplatesPanel';
import WorkspacesPanel from './WorkspacesPanel';
import ConnectorScopesPanel from './ConnectorScopesPanel';
import BackupSettingsPanel from './BackupSettingsPanel';
import UatReadinessPanel from './UatReadinessPanel';
import FeatureCompletionPanel from './FeatureCompletionPanel';
import UserGuideAccessSettingsPanel from './UserGuideAccessSettingsPanel';
import UserRoleManagementPanel from './UserRoleManagementPanel';
import MasterDataPanel from './MasterDataPanel';
import MetadataFieldsPanel from './MetadataFieldsPanel';
import McpAccessPanel from './McpAccessPanel';
import DepartmentQuotaPanel from './DepartmentQuotaPanel';
import SearchVocabularyEditor from './SearchVocabularyEditor';
import { useT } from '../../i18n';
import type { SettingsAccessLevel, SettingsAccessMap, SettingsSectionKey, SharedProps } from '../../types';
Chart.register(ArcElement, Tooltip, Legend);

type SettingsTab='general'|'users'|'fonts'|'search'|'metadata'|'upload'|'security'|'notifications'|'backup'|'readiness'|'lifecycle'|'completion'|'guide';
interface Props {
 active:boolean; aiSearchSettings:AiSearchSettings; aiTaggingSettings:AiTaggingSettings; metadataFields:MetadataFieldDefinition[]; mcpToolCount:number; categories:Category[]; departments:Department[]; users:User[]; departmentStorage:DepartmentStorage[]; currentUser:User; organizationUnits:OrganizationUnit[]; portalRoles:PortalRole[]; userGroups:UserGroup[]; networkPolicySummary:NetworkPolicySummary; appVersion:AppVersion; stats?:Stats; simulatedRole:string;
 canConfigCategories:boolean; canManageDepartments:boolean; fontFamilies:FontFamily[]; appearanceSettings:FontAssignments; searchSettings:SearchSettings; masterData:MasterDataMap; metadataSettings:MetadataSettings; notificationSettings:NotificationChannelSettings; notificationEscalation:NotificationEscalationSettings; uploadSettings:UploadSettings; securityAuthSettings:SecurityAuthSettings; accessMaturitySettings:AccessMaturitySettings; backupSettings:BackupSettings; backupRuns:BackupRunRow[]; restoreVerifications:RestoreVerificationRow[]; backupStatus:BackupStatusSummary; readinessData:ReadinessData; featureCompletionSettings?:Record<string,Record<string,unknown>>;
 onCategoryModal:(s:{mode:'add-category'|'add-subcategory'|'edit-category'|'edit-subcategory';categoryId?:number|null;subcategoryId?:number|null})=>void; onSuccess:(msg:string)=>void; onError:(msg:string)=>void;
}
function formatBytes(bytes:number){if(!bytes)return'0 B';const k=1024,s=['B','KB','MB','GB','TB'];const i=Math.floor(Math.log(Math.max(bytes,1))/Math.log(k));return`${(bytes/Math.pow(k,i)).toFixed(1)} ${s[i]}`}
const Toggle=({checked,onChange}:{checked:boolean;onChange:(v:boolean)=>void})=><label className="toggle-switch"><input type="checkbox" checked={checked} onChange={e=>onChange(e.target.checked)}/><span className="toggle-track"/></label>;
const Guide=({children}:{children:React.ReactNode})=><div className="admin-guide"><BookOpen size={14} style={{verticalAlign:-2,marginRight:6,color:'var(--color-primary)'}}/>{children}</div>;


/**
 * A Settings tab and the section a Super Admin grants it through. The tab key
 * is historic ('general'); the section key is what the server enforces.
 * (Review F05.)
 */
const SETTINGS_TABS: { tab: SettingsTab; section: SettingsSectionKey; label: string; icon?: 'users'|'lifecycle'|'fonts'|'search'|'metadata'|'upload'|'security'|'notifications'|'backup'|'readiness'|'guide'|'completion' }[] = [
    { tab: 'general', section: 'system', label: 'settings.tab_system' },
    { tab: 'users', section: 'users', label: 'settings.tab_users', icon: 'users' },
    { tab: 'lifecycle', section: 'lifecycle', label: 'settings.tab_lifecycle', icon: 'lifecycle' },
    { tab: 'fonts', section: 'fonts', label: 'settings.tab_fonts', icon: 'fonts' },
    { tab: 'search', section: 'search', label: 'settings.tab_search', icon: 'search' },
    { tab: 'metadata', section: 'metadata', label: 'settings.tab_metadata', icon: 'metadata' },
    { tab: 'upload', section: 'upload', label: 'settings.tab_upload', icon: 'upload' },
    { tab: 'security', section: 'security', label: 'settings.tab_security', icon: 'security' },
    { tab: 'notifications', section: 'notifications', label: 'settings.tab_notifications', icon: 'notifications' },
    { tab: 'backup', section: 'backup', label: 'settings.tab_backup', icon: 'backup' },
    { tab: 'readiness', section: 'readiness', label: 'settings.tab_readiness', icon: 'readiness' },
    { tab: 'guide', section: 'guide', label: 'settings.tab_guide', icon: 'guide' },
    { tab: 'completion', section: 'completion', label: 'settings.tab_completion', icon: 'completion' },
];
/** Role simulation may narrow what is shown, never widen it. */
const SIMULATED_SECTIONS: Record<string, SettingsSectionKey[]> = {
    'department-admin': ['system', 'users', 'lifecycle'],
};
const TAB_ICON: Record<string, React.ReactNode> = {
    users: <UserCog size={14}/>, lifecycle: <RotateCcw size={14}/>, fonts: <Type size={14}/>,
    search: <Search size={14}/>, metadata: <SlidersHorizontal size={14}/>, upload: <Upload size={14}/>,
    security: <SlidersHorizontal size={14}/>, notifications: <Bell size={14}/>,
    backup: <DatabaseBackup size={14}/>, readiness: <ShieldCheck size={14}/>,
    guide: <BookOpen size={14}/>, completion: <GitBranch size={14}/>,
};

export default function SettingsPanel(p:Props){
 const t=useT();
 const isSuper=p.simulatedRole==='super-admin';
 const isLifecycleAdmin=['super-admin','department-admin'].includes(p.simulatedRole);
 const sharedAccess=((usePage().props as unknown as SharedProps).settingsAccess||{}) as SettingsAccessMap;
 const simulating=p.simulatedRole!==p.currentUser.role;
 const sectionLevel=(key:SettingsSectionKey):SettingsAccessLevel=>{
  if(simulating&&p.simulatedRole!=='super-admin'&&!(SIMULATED_SECTIONS[p.simulatedRole]||[]).includes(key))return 'none';
  return sharedAccess[key]||'none';
 };
 const visibleTabs=SETTINGS_TABS.filter(x=>sectionLevel(x.section)!=='none');
 const [tab,setTab]=useState<SettingsTab>('general');
 const activeTabRow=visibleTabs.find(x=>x.tab===tab)||visibleTabs[0];
 const activeSection=activeTabRow?.section;
 const readOnly=Boolean(activeSection)&&sectionLevel(activeSection as SettingsSectionKey)==='view';
 useEffect(()=>{if(activeTabRow&&activeTabRow.tab!==tab)setTab(activeTabRow.tab)},[activeTabRow,tab]);
 const safeStats=p.stats??{total_files:0,total_size:0,by_type:{video:0,image:0,audio:0,document:0}};
 const [fonts,setFonts]=useState<FontAssignments>(p.appearanceSettings);
 // Optional AI search. The key is write-only: it is never sent to the screen,
 // so an empty box means "keep what is stored". (Review F07.)
 const [ai,setAi]=useState(p.aiSearchSettings);
 const [aiKey,setAiKey]=useState('');
 const [aiProbe,setAiProbe]=useState('');
 // On-demand AI tagging. Its own setting, its own endpoint; nothing here
 // touches search. (Review F08.)
 const [tagAi,setTagAi]=useState(p.aiTaggingSettings);
 const [tagAiKey,setTagAiKey]=useState('');
 const saveTagAi=()=>router.patch('/settings/tagging/ai',{...tagAi,api_key:tagAiKey},{preserveScroll:true,onSuccess:()=>setTagAiKey('')});
 const [aiTesting,setAiTesting]=useState(false);
 const [aiResult,setAiResult]=useState('');
 const saveAi=()=>router.patch('/settings/search/ai',{...ai,api_key:aiKey},{preserveScroll:true,onSuccess:()=>setAiKey('')});
 const testAi=async()=>{setAiTesting(true);setAiResult('');try{
   const r=await fetch('/settings/search/ai/test',{method:'POST',headers:{'X-CSRF-TOKEN':csrf(),'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({query:aiProbe.trim()})});
   const d=await r.json();setAiResult(d.message||'');
  }catch(e){setAiResult(e instanceof Error?e.message:'')}finally{setAiTesting(false)}};
 const [fontName,setFontName]=useState(''); const [fontWeight,setFontWeight]=useState('400'); const [fontStyle,setFontStyle]=useState('normal'); const [fontScripts,setFontScripts]=useState<string[]>(['latin']); const [fontFile,setFontFile]=useState<File|null>(null);
 const [search,setSearch]=useState<SearchSettings>({...p.searchSettings}); const [exactField,setExactField]=useState('');
 const [synonymGroups,setSynonymGroups]=useState<string[][]>(p.searchSettings.synonym_groups||[]); const [aliasGroups,setAliasGroups]=useState<string[][]>(p.searchSettings.alias_groups||[]);
 const [metadata,setMetadata]=useState<MetadataSettings>({...p.metadataSettings});
 const [masterType,setMasterType]=useState<MasterDataType>('event'); const [masterName,setMasterName]=useState(''); const [masterCode,setMasterCode]=useState(''); const [masterParent,setMasterParent]=useState(''); const [masterAliases,setMasterAliases]=useState('');
 const [notify,setNotify]=useState<NotificationChannelSettings>(JSON.parse(JSON.stringify(p.notificationSettings||{})));
 const [escalation,setEscalation]=useState<NotificationEscalationSettings>({...p.notificationEscalation});
 const [testRecipients,setTestRecipients]=useState<Record<string,string>>({email:'',whatsapp:'',sms:''});
 const [testingChannel,setTestingChannel]=useState<string>('');
 const [uploadSettings,setUploadSettings]=useState<UploadSettings>({...p.uploadSettings});
 const [securityAuth,setSecurityAuth]=useState<SecurityAuthSettings>({...p.securityAuthSettings});
 const [accessMaturity,setAccessMaturity]=useState<AccessMaturitySettings>({...p.accessMaturitySettings});
 const [extensionText,setExtensionText]=useState((p.uploadSettings.allowed_extensions||[]).join(', '));
 const [recycleItems,setRecycleItems]=useState<RecycleBinItem[]>([]);
 const [recycleLoading,setRecycleLoading]=useState(false);
 const csrf=()=>document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')||'';
 const fontBySlug=useMemo(()=>new Map(p.fontFamilies.map(f=>[f.slug,f])),[p.fontFamilies]);
 const customFontCss=useMemo(()=>p.fontFamilies.filter(f=>f.source==='custom').flatMap(f=>f.files.map(file=>`@font-face{font-family:${JSON.stringify(f.css_family)};src:url(${JSON.stringify(file.asset_url)});font-weight:${file.weight};font-style:${file.style};font-display:swap}`)).join('\n'),[p.fontFamilies]);
 useEffect(()=>{document.getElementById('admin-font-preview-runtime')?.remove();if(!customFontCss)return;const el=document.createElement('style');el.id='admin-font-preview-runtime';el.textContent=customFontCss;document.head.appendChild(el);return()=>el.remove();},[customFontCss]);
 const fontNameOf=(slug:string)=>fontBySlug.get(slug)?.css_family||slug.replace(/-/g,' ');
 const applyLocal=()=>{document.documentElement.style.setProperty('--font-global',`'${fontNameOf(fonts.global)}', sans-serif`);document.documentElement.style.setProperty('--font-body','var(--font-global)');document.documentElement.style.setProperty('--font-heading','var(--font-global)');document.documentElement.style.setProperty('--font-english',`'${fontNameOf(fonts.english)}', sans-serif`);document.documentElement.style.setProperty('--font-hindi',`'${fontNameOf(fonts.hindi)}', sans-serif`);document.documentElement.style.setProperty('--font-gujarati',`'${fontNameOf(fonts.gujarati)}', sans-serif`)};
 const [categorySearch,setCategorySearch]=useState('');
 const categoryQuery=categorySearch.trim().toLowerCase();
 const visibleCategories=!categoryQuery?p.categories.map(c=>({category:c,subcategories:c.subcategories}))
  :p.categories.flatMap(c=>{const catHit=c.name.toLowerCase().includes(categoryQuery),subHits=c.subcategories.filter(x=>x.name.toLowerCase().includes(categoryQuery));
   if(catHit)return [{category:c,subcategories:c.subcategories}];
   if(subHits.length)return [{category:c,subcategories:subHits}];
   return []});
 const deleteCategory=(id:number,name:string,count:number)=>{if(!p.canConfigCategories)return p.onError(t('settings.access_denied'));if(!confirm(count?t('settings.cat_delete_with_files',{name,count}):t('settings.cat_delete_confirm',{name})))return;router.delete(`/categories/${id}`,{preserveState:true,onSuccess:()=>p.onSuccess(t('settings.deleted_name',{name})),onError:()=>p.onError(t('settings.cat_delete_failed'))})};
 const deleteSub=(id:number,name:string)=>{if(confirm(t('settings.folder_delete_confirm',{name})))router.delete(`/subcategories/${id}`,{preserveState:true,onSuccess:()=>p.onSuccess(t('settings.deleted_name',{name}))})};
 const createDepartment=()=>{const name=prompt(t('settings.enter_dept_name'))?.trim();if(name)router.post('/departments',{name},{preserveState:true,onSuccess:()=>p.onSuccess(t('settings.created_name',{name})),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.failed')))})};
 const renameDepartment=(d:Department)=>{const name=prompt(t('settings.rename_dept_prompt'),d.name)?.trim();if(name&&name!==d.name)router.patch(`/departments/${d.id}`,{name,is_active:d.is_active},{preserveState:true,onSuccess:()=>p.onSuccess(t('settings.dept_renamed'))})};
 const toggleDepartment=(d:Department)=>router.patch(`/departments/${d.id}`,{name:d.name,is_active:!d.is_active},{preserveState:true,onSuccess:()=>p.onSuccess(d.is_active?t('settings.dept_disabled',{name:d.name}):t('settings.dept_enabled',{name:d.name})),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.dept_update_failed')))});
 const deleteDepartment=(d:Department)=>{if(confirm(t('settings.dept_delete_confirm',{name:d.name})))router.delete(`/departments/${d.id}`,{preserveState:true,onSuccess:()=>p.onSuccess(t('settings.dept_deleted')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.failed')))})};
 const chartData={labels:[t('settings.chart_videos'),t('settings.chart_images'),t('settings.chart_audios'),t('settings.chart_docs')],datasets:[{data:[safeStats.by_type.video,safeStats.by_type.image,safeStats.by_type.audio,safeStats.by_type.document].map(v=>+(v/1024/1024).toFixed(0)),backgroundColor:['#e76f51','#2a9d8f','#e9c46a','#f4a261'],borderWidth:0}]};
 const chartOptions={responsive:true,maintainAspectRatio:false,plugins:{legend:{position:'right' as const,labels:{color:'#94a3b8',font:{family:'Hind Vadodara',size:11}}}},cutout:'65%'};
 const saveFonts=()=>router.patch('/settings/appearance/fonts',fonts,{preserveState:true,onSuccess:()=>{applyLocal();p.onSuccess(t('settings.fonts_applied'));},onError:e=>p.onError(String(Object.values(e)[0]||t('settings.fonts_failed')))});
 const uploadFont=()=>{if(!fontFile||!fontName.trim())return p.onError(t('settings.font_file_required'));router.post('/settings/fonts/upload',{family_name:fontName.trim(),weight:Number(fontWeight),style:fontStyle,scripts:fontScripts,font:fontFile},{forceFormData:true,preserveScroll:true,onSuccess:()=>{p.onSuccess(t('settings.font_uploaded'));setFontFile(null);setFontName('')},onError:e=>p.onError(String(Object.values(e)[0]||t('settings.font_upload_failed')))})};
 const saveSearch=()=>{const clean=(gs:string[][])=>gs.map(g=>g.map(w=>w.trim()).filter(Boolean)).filter(g=>g.length>=2);
  const payload={...search,synonym_groups:clean(synonymGroups),alias_groups:clean(aliasGroups),hybrid_semantic_enabled:false};router.patch('/settings/search',payload,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.search_saved')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.search_failed')))})};
 const addExact=()=>{const v=exactField.trim().replace(/[^A-Za-z0-9_]/g,'');if(v&&!search.exact_fields.includes(v))setSearch({...search,exact_fields:[...search.exact_fields,v]});setExactField('')};
 const saveUploadSettings=()=>{const allowed=Array.from(new Set(extensionText.split(/[,\s]+/).map(x=>x.trim().replace(/^\./,'').toLowerCase()).filter(Boolean)));router.patch('/settings/upload',{...uploadSettings,allowed_extensions:allowed},{preserveScroll:true,onSuccess:()=>{setUploadSettings({...uploadSettings,allowed_extensions:allowed});p.onSuccess(t('settings.upload_saved'));},onError:e=>p.onError(String(Object.values(e)[0]||t('settings.upload_failed')))})};
 const saveSecurityAuth=()=>router.patch('/settings/security-auth',securityAuth,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.security_saved')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.security_failed')))});
 const saveAccessMaturity=()=>router.patch('/settings/access-maturity',accessMaturity,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.access_saved')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.access_failed')))});

 const saveMetadata=()=>router.patch('/settings/metadata',metadata as any,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.metadata_saved')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.metadata_failed')))});
 const masterValues=(type:MasterDataType)=>p.masterData[type]||[];
 const parentOptions=masterType==='state'?masterValues('country'):masterType==='city'?masterValues('state'):masterType==='mandir'?masterValues('city'):[];
 const createMaster=()=>{if(!masterName.trim())return p.onError(t('settings.master_value_name_required'));router.post('/settings/master-data',{type:masterType,name:masterName.trim(),code:masterCode.trim()||null,parent_id:masterParent?Number(masterParent):null,aliases:masterAliases.split(',').map(x=>x.trim()).filter(Boolean),is_active:true},{preserveScroll:true,onSuccess:()=>{p.onSuccess(t('settings.master_created'));setMasterName('');setMasterCode('');setMasterParent('');setMasterAliases('');},onError:e=>p.onError(String(Object.values(e)[0]||t('settings.master_create_failed')))})};
 const toggleMaster=(item:any)=>router.patch(`/settings/master-data/${item.id}`,{name:item.name,code:item.code,parent_id:item.parent_id,aliases:item.aliases||[],is_active:!item.is_active,sort_order:item.sort_order||0},{preserveScroll:true,onSuccess:()=>p.onSuccess(item.is_active?t('settings.master_deactivated',{name:item.name}):t('settings.master_activated',{name:item.name})),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.master_update_failed')))});
 const deleteMaster=(item:any)=>confirm(t('settings.master_delete_confirm',{name:item.name}))&&router.delete(`/settings/master-data/${item.id}`,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.master_deleted')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.master_delete_failed')))});
 const saveNotify=()=>router.patch('/settings/notifications',notify as any,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.notifications_saved')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.notifications_failed')))});
 const setNotifyChannel=(channel:'portal'|'email'|'whatsapp'|'sms',key:string,value:any)=>setNotify(n=>({...n,[channel]:{...(n as any)[channel],[key]:value}}));
 const setEventChannel=(event:string,channel:'portal'|'email'|'whatsapp'|'sms',value:boolean)=>setNotify(n=>({...n,events:{...(n.events||{}),[event]:{...(n.events?.[event]||{portal:false,email:false,whatsapp:false,sms:false}),[channel]:value}}}));
 const saveEscalation=()=>router.patch('/settings/notifications/escalation',escalation as any,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.escalation_saved')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.escalation_failed')))});
 const testChannel=async(channel:'portal'|'email'|'whatsapp'|'sms')=>{setTestingChannel(channel);try{const r=await fetch('/settings/notifications/test',{method:'POST',headers:{'X-CSRF-TOKEN':csrf(),'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({channel,recipient:channel==='portal'?'':testRecipients[channel]||''})});const d=await r.json();if(!r.ok)throw new Error(d.message||t('settings.channel_test_failed'));p.onSuccess(d.message||t('settings.channel_test_queued'))}catch(e){p.onError(e instanceof Error?e.message:t('settings.channel_test_failed'))}finally{setTestingChannel('')}};
 const loadRecycle=async()=>{if(!isLifecycleAdmin)return;setRecycleLoading(true);try{const r=await fetch('/files/recycle-bin/items',{headers:{Accept:'application/json'}});const data=await r.json();if(!r.ok)throw new Error(data.message||t('settings.recycle_load_failed'));setRecycleItems(data.items||[])}catch(e){p.onError(e instanceof Error?e.message:t('settings.recycle_load_failed'))}finally{setRecycleLoading(false)}};
 useEffect(()=>{if(tab==='lifecycle'&&isLifecycleAdmin)void loadRecycle()},[tab,p.simulatedRole]);
 const restoreRecycle=async(id:number)=>{try{const r=await fetch(`/files/recycle-bin/${id}/restore`,{method:'POST',headers:{'X-CSRF-TOKEN':csrf(),'Accept':'application/json'}});const d=await r.json();if(!r.ok)throw new Error(d.message||t('settings.restore_failed'));p.onSuccess(d.message||t('settings.restored'));await loadRecycle();router.reload({only:['files','stats']})}catch(e){p.onError(e instanceof Error?e.message:t('settings.restore_failed'))}};
 const purgeRecycle=async(item:RecycleBinItem)=>{if(!isSuper||!confirm(t('settings.purge_confirm',{name:item.name})))return;try{const r=await fetch(`/files/recycle-bin/${item.id}/permanent`,{method:'DELETE',headers:{'X-CSRF-TOKEN':csrf(),'Accept':'application/json'}});const d=await r.json();if(!r.ok)throw new Error(d.message||t('settings.permanent_delete_failed'));p.onSuccess(d.message||t('settings.permanently_deleted'));await loadRecycle()}catch(e){p.onError(e instanceof Error?e.message:t('settings.permanent_delete_failed'))}};
 const fontOptions=p.fontFamilies.filter(f=>f.is_active);
 if(!p.active)return null;
 return <section className="module-panel active" id="settings-panel">
  <div className="page-title-section"><div><h1 className="page-title"><Info size={28} style={{color:'var(--color-primary)'}}/>{t('settings.title')}</h1><p className="page-subtitle">{t('settings.subtitle')}</p></div></div>
  <div className="settings-tabs">{visibleTabs.map(x=><button key={x.tab} className={`settings-tab ${tab===x.tab?'active':''}`} onClick={()=>setTab(x.tab)}>{x.icon?TAB_ICON[x.icon]:null} {t(x.label)}</button>)}</div>
  {visibleTabs.length===0&&<div className="admin-guide">{t('settings.no_sections')}</div>}
  {readOnly&&<div className="admin-guide"><LockKeyhole size={14} style={{verticalAlign:-2,marginRight:6}}/>{t('settings.read_only')}</div>}
  <fieldset disabled={readOnly} style={{border:0,padding:0,margin:0,minInlineSize:'auto'}}>

  {tab==='general'&&<>
   <div className="settings-card" style={{marginBottom:20,borderColor:'var(--color-primary)'}}><h2 className="settings-card-title"><Info size={18}/> {t('settings.system_information')}</h2><div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(170px,1fr))',gap:12,marginTop:12}}>{[['settings.app_version',`v${p.appVersion.current}`],['settings.release_type',p.appVersion.release_type],['settings.release_date',p.appVersion.release_date],['settings.release',p.appVersion.release_name],['settings.previous',`v${p.appVersion.previous}`]].map(([a,b])=><div key={a} style={{padding:13,background:'var(--bg-input)',borderRadius:'var(--radius-md)',border:'1px solid var(--border-color)'}}><div style={{fontSize:10.5,color:'var(--text-muted)'}}>{t(a)}</div><div style={{fontWeight:800,marginTop:3,color:a==='settings.app_version'?'var(--color-primary)':'inherit'}}>{b}</div></div>)}</div></div>
   <div className="settings-grid"><div className="settings-card"><h2 className="settings-card-title"><Building2 size={18}/> {t('settings.department_management')}</h2>
   <Guide>{t('settings.department_guide')}</Guide>
   {p.departments.map(d=>{const users=d.users_count??0,assets=d.media_files_count??0,units=d.organization_units_count??0,inUse=users>0||assets>0||units>0;
    const blockReason=users>0?t('settings.block_users',{count:users}):assets>0?t('settings.block_assets',{count:assets}):units>0?t('settings.block_units',{count:units}):'';
    return <div key={d.id} className="category-manager-item" style={{background:'var(--bg-input)',marginBottom:6,gap:10}}>
     <div><b>{d.name}</b><div style={{fontSize:10,color:'var(--text-muted)'}}>{d.is_system?t('settings.system_department'):d.is_active?t('status.active'):t('status.inactive')}{!d.is_system&&` · ${t('settings.dept_counts',{users,assets})}`}</div></div>
     {p.canManageDepartments&&!d.is_system&&<div style={{display:'flex',gap:6,alignItems:'center'}}>
      <button className="btn btn-secondary" onClick={()=>toggleDepartment(d)}>{d.is_active?t('settings.disable'):t('settings.enable')}</button>
      <button className="btn btn-secondary" title={t('settings.rename_item',{name:d.name})} onClick={()=>renameDepartment(d)}><Pencil size={12}/></button>
      <button className="queue-remove-btn" disabled={inUse} title={inUse?t('settings.cannot_delete',{reason:blockReason}):t('settings.delete_item',{name:d.name})} style={inUse?{opacity:.35,cursor:'not-allowed'}:undefined} onClick={()=>{if(inUse)return p.onError(t('settings.cannot_delete_error',{name:d.name,reason:blockReason}));deleteDepartment(d)}}><Trash2 size={14}/></button>
     </div>}</div>})}
   {p.canManageDepartments&&<button className="btn btn-primary" style={{width:'100%',marginTop:8}} onClick={createDepartment}><Plus size={15}/> {t('settings.create_department')}</button>}</div>
   {isSuper&&<DepartmentQuotaPanel departmentStorage={p.departmentStorage} defaultQuotaGb={Number((p.featureCompletionSettings?.storage_quotas as Record<string,unknown>)?.default_quota_gb??0)} warningPercent={Number((p.featureCompletionSettings?.storage_quotas as Record<string,unknown>)?.warning_percent??80)} onSuccess={p.onSuccess} onError={p.onError}/>}
   {!isSuper&&<div className="settings-card"><h2 className="settings-card-title"><FolderTree size={18}/> {t('settings.category_management')}</h2>
   <Guide>{t('settings.category_guide')}</Guide>
   <input className="category-manager-search" value={categorySearch} onChange={e=>setCategorySearch(e.target.value)} placeholder={t('settings.category_search')} aria-label={t('settings.search_categories')}/>
   {visibleCategories.map(({category:c,subcategories})=><div key={c.id} style={{padding:10,background:'var(--bg-input)',borderRadius:'var(--radius-md)',marginBottom:8}}>
    <div style={{display:'flex',justifyContent:'space-between',alignItems:'center',gap:10}}><b>{c.name} ({c.files_count})</b>{p.canConfigCategories&&<div style={{display:'flex',gap:6,alignItems:'center'}}>
     <button className="btn btn-secondary" title={t('settings.add_sub_under',{name:c.name})} onClick={()=>p.onCategoryModal({mode:'add-subcategory',categoryId:c.id})}><Plus size={12}/> {t('settings.sub')}</button>
     <button className="btn btn-secondary" title={t('settings.rename_item',{name:c.name})} onClick={()=>p.onCategoryModal({mode:'edit-category',categoryId:c.id})}><Pencil size={12}/></button>
     <button className="queue-remove-btn" title={t('settings.delete_item',{name:c.name})} onClick={()=>deleteCategory(c.id,c.name,c.files_count)}><Trash2 size={14}/></button></div>}</div>
    {subcategories.length===0&&<div style={{fontSize:11,color:'var(--text-muted)',padding:'6px 8px',fontStyle:'italic'}}>{t('settings.no_subcategory')}</div>}
    {subcategories.map(s=><div key={s.id} style={{display:'flex',justifyContent:'space-between',alignItems:'center',gap:10,fontSize:12,padding:'4px 8px'}}><span>— {s.name} ({s.files_count})</span>{p.canConfigCategories&&<div style={{display:'flex',gap:6,alignItems:'center'}}>
     <button className="queue-remove-btn" title={t('settings.edit_item',{name:s.name})} onClick={()=>p.onCategoryModal({mode:'edit-subcategory',categoryId:c.id,subcategoryId:s.id})}><Pencil size={12}/></button>
     <button className="queue-remove-btn" title={t('settings.delete_item',{name:s.name})} onClick={()=>deleteSub(s.id,s.name)}><X size={12}/></button></div>}</div>)}
   </div>)}
   {categoryQuery&&visibleCategories.length===0&&<div style={{fontSize:12,color:'var(--text-muted)',padding:'10px 2px'}}>{t('settings.no_category_match',{query:categorySearch})}</div>}
   {p.canConfigCategories&&<div style={{display:'flex',gap:8,marginTop:10}}>
    <button className="btn btn-primary" style={{flex:1}} onClick={()=>p.onCategoryModal({mode:'add-category'})}><Plus size={15}/> {t('settings.add_main_category')}</button>
    <button className="btn btn-secondary" style={{flex:1}} onClick={()=>p.onCategoryModal({mode:'add-subcategory'})}><Plus size={15}/> {t('settings.add_subcategory')}</button></div>}</div>}
   <div className="settings-card"><h2 className="settings-card-title"><PieChart size={18}/> {t('settings.repository_allocation')}</h2><div style={{height:220}}><Doughnut data={chartData} options={chartOptions}/></div><div style={{textAlign:'center',fontSize:12,marginTop:8}}>{t('settings.used')}: <b>{formatBytes(safeStats.total_size)}</b></div></div></div>
  </>}

  {tab==='users'&&isLifecycleAdmin&&<UserRoleManagementPanel currentUser={p.currentUser} users={p.users} departments={p.departments} organizationUnits={p.organizationUnits} portalRoles={p.portalRoles} userGroups={p.userGroups} networkPolicy={p.networkPolicySummary} onSuccess={p.onSuccess} onError={p.onError}/>}

  {tab==='lifecycle'&&isLifecycleAdmin&&<div style={{display:'grid',gap:18}}>
   <Guide><b>{t('settings.lifecycle_guide_how_in')}</b> {t('settings.lifecycle_guide_in')} <b>{t('settings.lifecycle_guide_how_out')}</b> {t('settings.lifecycle_guide_out')}</Guide>
   <div className="settings-card"><h2 className="settings-card-title"><RotateCcw size={18}/> {t('settings.recycle_bin')}</h2><div style={{display:'flex',justifyContent:'space-between',alignItems:'center',marginBottom:10}}><div className="setting-help">{t('settings.retention_note')}</div><button className="btn btn-secondary" onClick={loadRecycle}>{t('settings.refresh')}</button></div>{recycleLoading?<div className="admin-guide">{t('settings.loading_deleted')}</div>:recycleItems.length===0?<div className="admin-guide">{t('settings.recycle_empty')}</div>:<div style={{display:'grid',gap:8}}>{recycleItems.map(item=><div className="setting-row" key={item.id}><div><div className="setting-title">{item.name} <span style={{fontSize:10,color:'var(--text-muted)'}}>v{item.current_version}</span></div><div className="setting-help">{item.type} · {formatBytes(item.size)} · {item.department||t('settings.unassigned')} · {t('settings.deleted_when',{when:new Date(item.deleted_at).toLocaleString()})}</div></div><div style={{display:'flex',gap:7}}><button className="btn btn-secondary" onClick={()=>restoreRecycle(item.id)}><RotateCcw size={13}/> {t('settings.restore')}</button>{isSuper&&<button className="queue-remove-btn" title={t('settings.permanent_delete')} onClick={()=>purgeRecycle(item)}><Trash2 size={15}/></button>}</div></div>)}</div>}</div>
  </div>}

  {tab==='fonts'&&isSuper&&<div style={{display:'grid',gap:18}}>
   <Guide><b>{t('settings.fonts_guide_title')}</b> {t('settings.fonts_guide')}</Guide>
   <div className="settings-card"><h2 className="settings-card-title"><Languages size={18}/> {t('settings.font_assignment')}</h2><div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(200px,1fr))',gap:12}}>{([['global','settings.font_global'],['english','settings.font_english'],['hindi','settings.font_hindi'],['gujarati','settings.font_gujarati']] as const).map(([key,label])=><div className="form-group" key={key}><label className="form-label">{t(label)}</label><select className="form-select" value={fonts[key]} onChange={e=>setFonts({...fonts,[key]:e.target.value})}>{fontOptions.map(f=><option key={f.id} value={f.slug}>{f.name} · {f.source}</option>)}</select></div>)}</div><div className="font-preview" style={{fontFamily:`'${fontNameOf(fonts.global)}',sans-serif`}}><div className="lang-en">English: The SMVS Asset Library — Fast search and secure access.</div><div className="lang-hi">हिन्दी: कार्यालय पोर्टल में आपका स्वागत है।</div><div className="lang-gu">ગુજરાતી: કાર્યાલય પોર્ટલમાં આપનું સ્વાગત છે.</div></div><div className="settings-actions"><button className="btn btn-primary" onClick={saveFonts}>{t('settings.apply_fonts')}</button><button className="btn btn-secondary" onClick={()=>setFonts({global:'hind-vadodara',gujarati:'hind-vadodara',hindi:'noto-sans-devanagari',english:'inter'})}><RotateCcw size={14}/> {t('settings.restore_font_defaults')}</button></div></div>
   <div className="settings-card"><h2 className="settings-card-title"><Upload size={18}/> {t('settings.custom_font_upload')}</h2><Guide>{t('settings.custom_font_guide')}</Guide><div style={{display:'grid',gridTemplateColumns:'2fr 1fr 1fr',gap:10,marginTop:12}}><input className="form-input" placeholder={t('settings.font_family_name')} value={fontName} onChange={e=>setFontName(e.target.value)}/><select className="form-select" value={fontWeight} onChange={e=>setFontWeight(e.target.value)}>{[100,200,300,400,500,600,700,800,900].map(w=><option key={w}>{w}</option>)}</select><select className="form-select" value={fontStyle} onChange={e=>setFontStyle(e.target.value)}><option>normal</option><option>italic</option></select></div><div style={{display:'flex',gap:12,marginTop:10,flexWrap:'wrap'}}>{['latin','gujarati','devanagari'].map(s=><label key={s}><input type="checkbox" checked={fontScripts.includes(s)} onChange={e=>setFontScripts(e.target.checked?[...fontScripts,s]:fontScripts.filter(x=>x!==s))}/> {s}</label>)}</div><input type="file" accept=".woff2,.woff,.ttf,.otf" style={{marginTop:10}} onChange={e=>setFontFile(e.target.files?.[0]||null)}/><button className="btn btn-primary" style={{marginTop:10}} onClick={uploadFont}>{t('settings.upload_font')}</button></div>
   <div className="settings-card"><h2 className="settings-card-title"><Type size={18}/> {t('settings.installed_fonts')}</h2>{p.fontFamilies.map(f=><div key={f.id} className="setting-row"><div><div className="setting-title" style={{fontFamily:`'${f.css_family}',sans-serif`}}>{f.name} {!f.is_active&&<span style={{fontSize:10,color:'var(--color-warning)'}}>{t('settings.inactive_marker')}</span>}</div><div className="setting-help">{t('settings.font_meta',{source:f.source,scripts:(f.scripts||[]).join(', '),weights:f.files.length?f.files.map(x=>x.weight).join(', '):t('settings.package_managed')})}</div></div><div style={{display:'flex',gap:6,flexWrap:'wrap'}}><button className="btn btn-secondary" onClick={()=>setFonts({...fonts,global:f.slug})}>{t('settings.set_global')}</button><button className="btn btn-secondary" onClick={()=>router.patch(`/settings/fonts/${f.id}/status`,{is_active:!f.is_active},{preserveScroll:true,onError:e=>p.onError(String(Object.values(e)[0]||t('settings.font_status_failed')))})}>{f.is_active?t('settings.deactivate'):t('settings.activate')}</button>{!f.is_system&&<button className="queue-remove-btn" title={t('settings.delete_custom_font')} onClick={()=>confirm(t('settings.delete_font_confirm',{name:f.name}))&&router.delete(`/settings/fonts/${f.id}`,{preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.font_deleted')),onError:e=>p.onError(String(Object.values(e)[0]||t('settings.font_delete_failed')))})}><Trash2 size={16}/></button>}</div></div>)}</div>
  </div>}

  {tab==='search'&&isSuper&&<div style={{display:'grid',gap:18}}>
   {/* Optional AI search. Default off, its own endpoint, and it never changes
       what a normal search does. (Review F07.) */}
   <div className="settings-card">
    <h2 className="settings-card-title"><Sparkles size={18}/> {t('settings.ai_search_title')}</h2>
    <Guide>{t('settings.ai_search_guide')}</Guide>
    <div className="setting-row" style={{marginTop:10}}>
     <div><div className="setting-title">{t('settings.ai_enable')}</div></div>
     <Toggle checked={ai.enabled} onChange={v=>setAi({...ai,enabled:v})}/>
    </div>
    <div className="settings-grid" style={{marginTop:10}}>
     <div className="form-group"><label className="form-label">{t('settings.ai_endpoint')}</label>
      <input className="form-input" value={ai.endpoint} onChange={e=>setAi({...ai,endpoint:e.target.value})} placeholder="https://…/v1/chat/completions"/></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_model')}</label>
      <input className="form-input" value={ai.model} onChange={e=>setAi({...ai,model:e.target.value})}/></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_key')}</label>
      <input className="form-input" type="password" value={aiKey} onChange={e=>setAiKey(e.target.value)} placeholder="••••••••"/>
      <div className="setting-help">{t('settings.ai_key_help')}</div></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_timeout')}</label>
      <input className="form-input" type="number" min={1} max={30} value={ai.timeout_seconds} onChange={e=>setAi({...ai,timeout_seconds:Number(e.target.value)||6})}/></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_max_terms')}</label>
      <input className="form-input" type="number" min={1} max={20} value={ai.max_terms} onChange={e=>setAi({...ai,max_terms:Number(e.target.value)||6})}/></div>
    </div>
    <div className="form-group" style={{marginTop:10}}><label className="form-label">{t('settings.ai_instructions')}</label>
     <textarea className="form-input" rows={3} value={ai.instructions} onChange={e=>setAi({...ai,instructions:e.target.value})} style={{resize:'vertical'}}/></div>
    <div className="settings-grid" style={{marginTop:10}}>
     <div className="form-group"><label className="form-label">{t('settings.ai_test')}</label>
      <input className="form-input" value={aiProbe} onChange={e=>setAiProbe(e.target.value)} placeholder={t('settings.ai_test_placeholder')}/></div>
     <div className="form-group" style={{alignSelf:'end'}}>
      <button className="btn btn-secondary" disabled={aiTesting||!aiProbe.trim()} onClick={testAi}>{t('settings.ai_run_test')}</button></div>
    </div>
    {aiResult&&<div className="admin-guide" style={{marginTop:8}}>{aiResult}</div>}
    <button className="btn btn-primary" style={{marginTop:12}} onClick={saveAi}>{t('settings.ai_save')}</button>
   </div>
   <Guide><b>{t('settings.search_guide_title')}</b> {t('settings.search_guide')} <b>{t('settings.search_guide_ai')}</b></Guide>
   <div className="settings-card"><h2 className="settings-card-title"><Database size={18}/> {t('settings.search_engine_mode')}</h2><div className="setting-row"><div className="setting-copy"><div className="setting-title">{t('settings.search_enabled')}</div><div className="setting-help">{t('settings.search_enabled_help')}</div></div><Toggle checked={search.enabled} onChange={v=>setSearch({...search,enabled:v})}/></div><div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(260px,1fr))',gap:10,marginTop:12}}><label className="admin-guide"><input type="radio" name="mode" checked={search.mode==='meilisearch'} onChange={()=>setSearch({...search,mode:'meilisearch'})}/> <b>{t('settings.mode_b')}</b><br/>{t('settings.mode_b_help')}</label><label className="admin-guide"><input type="radio" name="mode" checked={search.mode==='hybrid'} onChange={()=>setSearch({...search,mode:'hybrid'})}/> <b>{t('settings.mode_e')}</b><br/>{t('settings.mode_e_help')}</label></div></div>
   <div className="settings-card"><h2 className="settings-card-title"><Sparkles size={18}/> {t('settings.search_features')}</h2>{[
    ['search_ui_enabled','f_search_ui'],
    ['engine_pipeline_enabled','f_pipeline'],
    ['best_match_sort','f_best_match'],
    ['department_filter','f_department_filter'],
    ['fuzzy','f_fuzzy'],
    ['search_as_you_type','f_sayt'],
    ['synonyms','f_synonyms'],
    ['aliases','f_aliases'],
    ['transliteration','f_translit'],
    ['filters','f_filters'],
    ['exact_fields_enabled','f_exact'],
   ].map(([key,slug])=><div className="setting-row" key={key}><div className="setting-copy"><div className="setting-title">{t(`settings.${slug}`)}</div><div className="setting-help">{t(`settings.${slug}_help`)}</div><div className="setting-example">{t('settings.example_label',{example:t(`settings.${slug}_example`)})}</div></div><Toggle checked={Boolean(search[key as keyof SearchSettings])} onChange={v=>setSearch({...search,[key]:v})}/></div>)}</div>
   <div className="settings-card"><h2 className="settings-card-title">{t('settings.exact_fields')}</h2><Guide>{t('settings.exact_fields_guide')}</Guide><div className="chip-list" style={{marginTop:10}}>{search.exact_fields.map(x=><span className="config-chip" key={x}>{x}<button onClick={()=>setSearch({...search,exact_fields:search.exact_fields.filter(v=>v!==x)})}><X size={12}/></button></span>)}</div><div style={{display:'flex',gap:8,marginTop:10}}><input className="form-input" value={exactField} placeholder={t('settings.field_name')} onChange={e=>setExactField(e.target.value)} onKeyDown={e=>e.key==='Enter'&&(e.preventDefault(),addExact())}/><button className="btn btn-secondary" onClick={addExact}><Plus size={14}/> {t('settings.add')}</button></div></div>
   <div className="settings-grid">
    <SearchVocabularyEditor title={t('settings.synonym_groups')} guide={t('settings.synonym_guide')}
     example="SMVS" value={synonymGroups} onChange={setSynonymGroups}/>
    <SearchVocabularyEditor title={t('settings.alias_groups')} guide={t('settings.alias_guide')}
     example="અમદાવાદ" value={aliasGroups} onChange={setAliasGroups}/>
   </div>
   <div className="settings-card"><h2 className="settings-card-title">{t('settings.semantic_title')}</h2><div className="admin-guide" style={{opacity:.8}}><b>{t('settings.semantic_deferred')}</b> {t('settings.semantic_help')}</div></div>
   <div style={{display:'flex',gap:10}}><button className="btn btn-primary" onClick={saveSearch}>{t('settings.save_search')}</button><button className="btn btn-secondary" onClick={()=>router.post('/settings/search/sync',{}, {preserveScroll:true,onSuccess:()=>p.onSuccess(t('settings.sync_requested'))})}>{t('settings.sync_meili')}</button></div>
  </div>}

  {tab==='metadata'&&isSuper&&<div style={{marginBottom:18}}><MetadataFieldsPanel fields={p.metadataFields} onSuccess={p.onSuccess} onError={p.onError}/></div>}
  {tab==='metadata'&&isSuper&&<div style={{marginBottom:18}}><AiProvidersPanel/></div>}
  {/* Folder templates sit with metadata: a template is where a project's context comes from. */}
  {tab==='metadata'&&isSuper&&<div style={{marginBottom:18}}><FolderTemplatesPanel/></div>}
  {/* Workspaces sit with users: a workspace is mostly about who is in it. */}
  {tab==='users'&&isSuper&&<div style={{marginBottom:18}}><WorkspacesPanel/></div>}
  {/* Approved connector folders sit with search: what they are for is being findable. */}
  {tab==='search'&&isSuper&&<div style={{marginBottom:18}}><ConnectorScopesPanel/></div>}
  {tab==='metadata'&&isSuper&&<div className="settings-card" style={{marginBottom:18}}>
    <h2 className="settings-card-title"><Sparkles size={18}/> {t('settings.ai_tagging_title')}</h2>
    <Guide>{t('settings.ai_tagging_guide')}</Guide>
    <div className="setting-help" style={{marginTop:6}}>{t('settings.ai_tagging_supported',{types:'JPG, PNG, WEBP, GIF'})}</div>
    <div className="setting-row" style={{marginTop:10}}>
     <div><div className="setting-title">{t('settings.ai_tagging_enable')}</div></div>
     <Toggle checked={tagAi.enabled} onChange={v=>setTagAi({...tagAi,enabled:v})}/>
    </div>
    <div className="settings-grid" style={{marginTop:10}}>
     <div className="form-group"><label className="form-label">{t('settings.ai_endpoint')}</label>
      <input className="form-input" value={tagAi.endpoint} onChange={e=>setTagAi({...tagAi,endpoint:e.target.value})} placeholder="https://…/v1/chat/completions"/></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_model')}</label>
      <input className="form-input" value={tagAi.model} onChange={e=>setTagAi({...tagAi,model:e.target.value})}/></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_key')}</label>
      <input className="form-input" type="password" value={tagAiKey} onChange={e=>setTagAiKey(e.target.value)} placeholder="••••••••"/>
      <div className="setting-help">{t('settings.ai_key_help')}</div></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_timeout')}</label>
      <input className="form-input" type="number" min={5} max={60} value={tagAi.timeout_seconds} onChange={e=>setTagAi({...tagAi,timeout_seconds:Number(e.target.value)||20})}/></div>
     <div className="form-group"><label className="form-label">{t('settings.ai_tagging_max')}</label>
      <input className="form-input" type="number" min={1} max={25} value={tagAi.max_tags} onChange={e=>setTagAi({...tagAi,max_tags:Number(e.target.value)||8})}/></div>
    </div>
    <div className="form-group" style={{marginTop:10}}><label className="form-label">{t('settings.ai_instructions')}</label>
     <textarea className="form-input" rows={3} value={tagAi.instructions} onChange={e=>setTagAi({...tagAi,instructions:e.target.value})} style={{resize:'vertical'}}/></div>
    <button className="btn btn-primary" style={{marginTop:12}} onClick={saveTagAi}>{t('settings.ai_tagging_save')}</button>
  </div>}
  {tab==='metadata'&&isSuper&&<div style={{display:'grid',gap:18}}>
   <Guide><b>{t('settings.metadata_guide_title')}</b> {t('settings.metadata_guide')}</Guide>
   <div className="settings-card"><h2 className="settings-card-title"><SlidersHorizontal size={18}/> {t('settings.mandatory_rules')}</h2><div style={{display:'grid',gridTemplateColumns:'repeat(auto-fit,minmax(190px,1fr))',gap:8}}>{[['year','fields.year'],['country_id','fields.country'],['state_id','fields.state'],['city_id','fields.city'],['mandir_id','fields.mandir'],['event_id','fields.event'],['person_id','fields.person'],['language_id','fields.language'],['media_type_id','fields.media_type'],['description','access.description']].map(([k,label])=><label key={k} className="admin-guide" style={{display:'flex',gap:8,alignItems:'center'}}><input type="checkbox" checked={metadata.required_fields.includes(k)} onChange={e=>setMetadata({...metadata,required_fields:e.target.checked?[...metadata.required_fields,k]:metadata.required_fields.filter(x=>x!==k)})}/>{t(label)}</label>)}</div><div className="settings-grid" style={{marginTop:12}}><div className="form-group"><label className="form-label">{t('settings.min_year')}</label><input className="form-input" type="number" value={metadata.years_min} onChange={e=>setMetadata({...metadata,years_min:Number(e.target.value)})}/></div><div className="form-group"><label className="form-label">{t('settings.max_year')}</label><input className="form-input" type="number" value={metadata.years_max} onChange={e=>setMetadata({...metadata,years_max:Number(e.target.value)})}/></div></div><div className="setting-row"><div><div className="setting-title">{t('settings.person_required')}</div><div className="setting-help">{t('settings.person_required_help')}</div></div><Toggle checked={metadata.person_required} onChange={v=>setMetadata({...metadata,person_required:v})}/></div><div className="setting-row"><div><div className="setting-title">{t('settings.free_tags')}</div><div className="setting-help">{t('settings.free_tags_help')}</div></div><Toggle checked={metadata.allow_free_tags} onChange={v=>setMetadata({...metadata,allow_free_tags:v})}/></div><button className="btn btn-primary" onClick={saveMetadata}>{t('settings.save_metadata')}</button></div>
   <MasterDataPanel masterData={p.masterData} categories={p.categories} onSuccess={p.onSuccess} onError={p.onError}/>
  </div>}


  {tab==='upload'&&isSuper&&<div style={{display:'grid',gap:18}}>
   <Guide><b>{t('settings.upload_guide_title')}</b> {t('settings.upload_guide')}</Guide>
   <div className="settings-card"><h2 className="settings-card-title"><Upload size={18}/> {t('settings.file_policy')}</h2>
    <div className="form-group"><label className="form-label">{t('settings.allowed_extensions')}</label><textarea className="form-input" rows={4} value={extensionText} onChange={e=>setExtensionText(e.target.value)} placeholder="mp4, mov, jpg, png, pdf, docx"/><div className="setting-help">{t('settings.allowed_extensions_help')}</div></div>
    <div className="settings-grid">
     <div className="form-group"><label className="form-label">{t('settings.max_file_size')}</label><input className="form-input" type="number" min={0} value={uploadSettings.max_file_size_mb} onChange={e=>setUploadSettings({...uploadSettings,max_file_size_mb:Number(e.target.value)})}/><div className="setting-help">{t('settings.max_file_size_help')}</div></div>
     <div className="form-group"><label className="form-label">{t('settings.max_batch')}</label><input className="form-input" type="number" min={0} value={uploadSettings.max_batch_count} onChange={e=>setUploadSettings({...uploadSettings,max_batch_count:Number(e.target.value)})}/><div className="setting-help">{t('settings.max_batch_help')}</div></div>
     <div className="form-group"><label className="form-label">{t('settings.chunk_threshold')}</label><input className="form-input" type="number" min={5} value={uploadSettings.chunk_threshold_mb} onChange={e=>setUploadSettings({...uploadSettings,chunk_threshold_mb:Number(e.target.value)})}/><div className="setting-help">{t('settings.chunk_threshold_help')}</div></div>
     <div className="form-group"><label className="form-label">{t('settings.chunk_size')}</label><input className="form-input" type="number" min={5} max={20} value={uploadSettings.chunk_size_mb} onChange={e=>setUploadSettings({...uploadSettings,chunk_size_mb:Number(e.target.value)})}/><div className="setting-help">{t('settings.chunk_size_help')}</div></div>
     <div className="form-group"><label className="form-label">{t('settings.chunk_retry')}</label><input className="form-input" type="number" min={1} max={10} value={uploadSettings.retry_count} onChange={e=>setUploadSettings({...uploadSettings,retry_count:Number(e.target.value)})}/></div>
    </div>
   </div>
   <div className="settings-card"><h2 className="settings-card-title"><Sparkles size={18}/> {t('settings.duplicate_integrity')}</h2>
    <div className="setting-row"><div><div className="setting-title">{t('settings.sha_duplicate')}</div><div className="setting-help">{t('settings.sha_duplicate_help')}</div></div><Toggle checked={uploadSettings.exact_duplicate_detection} onChange={v=>setUploadSettings({...uploadSettings,exact_duplicate_detection:v})}/></div>
    <div className="setting-row"><div><div className="setting-title">{t('settings.possible_duplicate')}</div><div className="setting-help">{t('settings.possible_duplicate_help')}</div></div><Toggle checked={uploadSettings.possible_duplicate_warning} onChange={v=>setUploadSettings({...uploadSettings,possible_duplicate_warning:v})}/></div>
    <button className="btn btn-primary" onClick={saveUploadSettings}>{t('settings.save_upload')}</button>
   </div>
  </div>}

  {tab==='security'&&isSuper&&<div style={{marginBottom:18}}><McpAccessPanel toolCount={p.mcpToolCount} onSuccess={p.onSuccess} onError={p.onError}/></div>}
  {tab==='security'&&isSuper&&<div style={{display:'grid',gap:18}}>
   <Guide><b>{t('settings.security_guide_title')}</b> {t('settings.security_guide')}</Guide>
   <div className="settings-card"><h2 className="settings-card-title"><SlidersHorizontal size={18}/> {t('settings.login_session_policy')}</h2><div className="settings-grid"><div className="form-group"><label className="form-label">{t('settings.failed_login_limit')}</label><input className="form-input" type="number" min={3} max={20} value={securityAuth.failed_login_limit} onChange={e=>setSecurityAuth({...securityAuth,failed_login_limit:Number(e.target.value)})}/></div><div className="form-group"><label className="form-label">{t('settings.lockout_minutes')}</label><input className="form-input" type="number" min={1} max={1440} value={securityAuth.lockout_minutes} onChange={e=>setSecurityAuth({...securityAuth,lockout_minutes:Number(e.target.value)})}/></div><div className="form-group"><label className="form-label">{t('settings.session_timeout')}</label><input className="form-input" type="number" min={5} max={1440} value={securityAuth.session_timeout_minutes} onChange={e=>setSecurityAuth({...securityAuth,session_timeout_minutes:Number(e.target.value)})}/></div><div className="form-group"><label className="form-label">{t('settings.password_min_length')}</label><input className="form-input" type="number" min={8} max={64} value={securityAuth.password_min_length} onChange={e=>setSecurityAuth({...securityAuth,password_min_length:Number(e.target.value)})}/></div></div><button className="btn btn-primary" onClick={saveSecurityAuth}>{t('settings.save_login_policy')}</button></div>
   <div className="settings-card"><h2 className="settings-card-title"><LockKeyhole size={18}/> {t('settings.temporary_access')}</h2><Guide>{t('settings.temporary_access_guide')}</Guide><div className="settings-grid"><div className="form-group"><label className="form-label">{t('settings.default_expiry')}</label><input className="form-input" type="number" min={0} max={8760} value={accessMaturity.default_expiry_hours} onChange={e=>setAccessMaturity({...accessMaturity,default_expiry_hours:Number(e.target.value)})}/></div><div className="form-group"><label className="form-label">{t('settings.signed_download')}</label><input className="form-input" type="number" min={1} max={1440} value={accessMaturity.signed_download_minutes} onChange={e=>setAccessMaturity({...accessMaturity,signed_download_minutes:Number(e.target.value)})}/></div><div className="form-group"><label className="form-label">{t('settings.max_bulk_files')}</label><input className="form-input" type="number" min={1} max={500} value={accessMaturity.max_bulk_request_files} onChange={e=>setAccessMaturity({...accessMaturity,max_bulk_request_files:Number(e.target.value)})}/></div></div><button className="btn btn-primary" onClick={saveAccessMaturity}>{t('settings.save_temp_access')}</button></div>
  </div>}


  {tab==='guide'&&isSuper&&<UserGuideAccessSettingsPanel settings={p.featureCompletionSettings?.user_guide||{}} departments={p.departments} users={p.users} onSuccess={p.onSuccess} onError={p.onError}/>}

  {tab==='completion'&&isSuper&&<FeatureCompletionPanel settings={p.featureCompletionSettings||{}} departments={p.departments} onSuccess={p.onSuccess} onError={p.onError}/>}

  {tab==='backup'&&isSuper&&<BackupSettingsPanel settings={p.backupSettings} runs={p.backupRuns} verifications={p.restoreVerifications} status={p.backupStatus} onSuccess={p.onSuccess} onError={p.onError}/>}

  {tab==='readiness'&&isSuper&&<UatReadinessPanel data={p.readinessData} onSuccess={p.onSuccess} onError={p.onError}/>}

  {tab==='notifications'&&isSuper&&<div style={{display:'grid',gap:18}}>
   <Guide><b>{t('settings.notify_guide_title')}</b> {t('settings.notify_guide')}</Guide>
   {(['portal','email','whatsapp','sms'] as const).map(channel=><div className="settings-card" key={channel}><div className="setting-row"><div><div className="settings-card-title" style={{margin:0,textTransform:'capitalize'}}><Bell size={17}/>{t('settings.channel_'+channel)}</div><div className="setting-help">{t('settings.channel_master_help')}</div></div><Toggle checked={Boolean((notify as any)[channel]?.enabled)} onChange={v=>setNotifyChannel(channel,'enabled',v)}/></div>{channel==='email'&&<div className="settings-grid"><input className="form-input" placeholder={t('settings.smtp_host')} value={notify.email?.host||''} onChange={e=>setNotifyChannel('email','host',e.target.value)}/><input className="form-input" type="number" placeholder={t('settings.port')} value={notify.email?.port||587} onChange={e=>setNotifyChannel('email','port',Number(e.target.value))}/><select className="form-select" value={notify.email?.encryption||'tls'} onChange={e=>setNotifyChannel('email','encryption',e.target.value)}><option value="tls">TLS</option><option value="ssl">SSL</option><option value="none">None</option></select><input className="form-input" placeholder={t('settings.username')} value={notify.email?.username||''} onChange={e=>setNotifyChannel('email','username',e.target.value)}/><input className="form-input" type="password" placeholder={notify.email?.password_set?t('settings.password_saved'):t('settings.smtp_password')} value={notify.email?.password||''} onChange={e=>setNotifyChannel('email','password',e.target.value)}/><input className="form-input" placeholder={t('settings.from_address')} value={notify.email?.from_address||''} onChange={e=>setNotifyChannel('email','from_address',e.target.value)}/><input className="form-input" placeholder={t('settings.from_name')} value={notify.email?.from_name||''} onChange={e=>setNotifyChannel('email','from_name',e.target.value)}/></div>}{channel==='whatsapp'&&<div className="settings-grid"><select className="form-select" value={notify.whatsapp?.provider||'meta-cloud-api'} onChange={e=>setNotifyChannel('whatsapp','provider',e.target.value)}><option value="meta-cloud-api">{t('settings.wa_meta')}</option><option value="generic-http">{t('settings.wa_generic')}</option></select><input className="form-input" placeholder={t('settings.api_endpoint_required')} value={notify.whatsapp?.endpoint||''} onChange={e=>setNotifyChannel('whatsapp','endpoint',e.target.value)}/><input className="form-input" placeholder={t('settings.phone_number_id')} value={notify.whatsapp?.phone_number_id||''} onChange={e=>setNotifyChannel('whatsapp','phone_number_id',e.target.value)}/><input className="form-input" placeholder={t('settings.business_account_id')} value={notify.whatsapp?.business_account_id||''} onChange={e=>setNotifyChannel('whatsapp','business_account_id',e.target.value)}/><input className="form-input" type="password" placeholder={notify.whatsapp?.token_set?t('settings.token_saved'):t('settings.access_token')} value={notify.whatsapp?.token||''} onChange={e=>setNotifyChannel('whatsapp','token',e.target.value)}/><input className="form-input" placeholder={t('settings.sender_display')} value={notify.whatsapp?.sender||''} onChange={e=>setNotifyChannel('whatsapp','sender',e.target.value)}/></div>}{channel==='sms'&&<div className="settings-grid"><input className="form-input" placeholder={t('settings.provider_name')} value={notify.sms?.provider||''} onChange={e=>setNotifyChannel('sms','provider',e.target.value)}/><input className="form-input" placeholder={t('settings.api_endpoint')} value={notify.sms?.endpoint||''} onChange={e=>setNotifyChannel('sms','endpoint',e.target.value)}/><input className="form-input" type="password" placeholder={notify.sms?.api_key_set?t('settings.api_key_saved'):t('settings.api_key')} value={notify.sms?.api_key||''} onChange={e=>setNotifyChannel('sms','api_key',e.target.value)}/><input className="form-input" placeholder={t('settings.sender_id')} value={notify.sms?.sender_id||''} onChange={e=>setNotifyChannel('sms','sender_id',e.target.value)}/></div>}<div style={{display:'flex',gap:8,marginTop:10,alignItems:'center'}}>{channel!=='portal'&&<input className="form-input" style={{maxWidth:320}} placeholder={channel==='email'?t('settings.test_email_address'):t('settings.test_phone_number')} value={testRecipients[channel]||''} onChange={e=>setTestRecipients({...testRecipients,[channel]:e.target.value})}/>}<button className="btn btn-secondary" disabled={testingChannel===channel} onClick={()=>testChannel(channel)}><Send size={14}/>{testingChannel===channel?` ${t('settings.queuing')}`:` ${t('settings.test_channel')}`}</button></div></div>)}
   <div className="settings-card"><h2 className="settings-card-title"><Send size={18}/> {t('settings.delivery_matrix')}</h2><Guide>{t('settings.delivery_matrix_guide')}</Guide><div style={{overflowX:'auto'}}><table style={{width:'100%',borderCollapse:'collapse'}}><thead><tr><th style={{textAlign:'left'}}>{t('settings.event')}</th>{['portal','email','whatsapp','sms'].map(c=><th key={c}>{t('settings.channel_'+c)}</th>)}</tr></thead><tbody>{Object.entries(notify.events||{}).map(([event,channels])=><tr key={event}><td style={{padding:'8px 4px'}}>{event.replaceAll('_',' ')}</td>{(['portal','email','whatsapp','sms'] as const).map(c=><td key={c} style={{textAlign:'center'}}><input type="checkbox" checked={Boolean(channels[c])} onChange={e=>setEventChannel(event,c,e.target.checked)}/></td>)}</tr>)}</tbody></table></div><button className="btn btn-primary" style={{marginTop:12}} onClick={saveNotify}>{t('settings.save_notifications')}</button></div>
   <div className="settings-card"><h2 className="settings-card-title"><Bell size={18}/> {t('settings.escalation_title')}</h2><Guide>{t('settings.escalation_guide')}</Guide><div className="setting-row"><div><div className="setting-title">{t('settings.escalation_enable')}</div><div className="setting-help">{t('settings.escalation_enable_help')}</div></div><Toggle checked={escalation.enabled} onChange={v=>setEscalation({...escalation,enabled:v})}/></div><div className="settings-grid"><div><label className="form-label">{t('settings.first_reminder')}</label><input className="form-input" type="number" min={1} value={escalation.first_after_hours} onChange={e=>setEscalation({...escalation,first_after_hours:Number(e.target.value)})}/></div><div><label className="form-label">{t('settings.repeat_every')}</label><input className="form-input" type="number" min={1} value={escalation.repeat_every_hours} onChange={e=>setEscalation({...escalation,repeat_every_hours:Number(e.target.value)})}/></div><div><label className="form-label">{t('settings.max_escalations')}</label><input className="form-input" type="number" min={1} max={20} value={escalation.max_escalations} onChange={e=>setEscalation({...escalation,max_escalations:Number(e.target.value)})}/></div></div><button className="btn btn-primary" style={{marginTop:12}} onClick={saveEscalation}>{t('settings.save_escalation')}</button></div>
  </div>}
  </fieldset>
 </section>
}
