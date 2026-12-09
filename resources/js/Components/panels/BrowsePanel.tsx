import { useMemo, useState } from 'react';
import { Archive, Clock3, Database, FileText, Box, Files, Image, Music, RotateCcw, Save, Search, Shield, SlidersHorizontal, Star, Trash2, Video, X, UploadCloud, FolderUp, Sparkles } from 'lucide-react';
import type { Category, AiSearchState, AccessPolicy, Department, FilterOwner, MasterDataMap, MasterDataValue, MediaFile, MetadataSettings, PaginatedResult, QuickViewCounts, SavedSearch, SearchSettings, Stats, User, UserRole } from '../../types';
import MediaCard from '../media/MediaCard';
import { useT } from '../../i18n';

interface BrowseFilters {
    /** The optional AI mode, asked for per query and never stored. (F07.) */
    ai?:string|boolean|null;
    search?: string; scope?: 'everywhere'|'current_department'; type?: string; sort?: string;
    department_id?: number|null; category_id?: number|null; subcategory_id?: number|null; access_policy?: AccessPolicy|null;
    year?: number|null; country_id?: number|null; state_id?: number|null; city_id?: number|null; mandir_id?: number|null;
    event_id?: number|null; person_id?: number|null; language_id?: number|null; media_type_id?: number|null;
    asset_status?: string|null; source_type?: string|null; uploaded_by?: number|null; date_from?: string|null; date_to?: string|null;
    quick_view?: 'favorites'|'recent'|null; page?: number;
}

interface Props {
    active: boolean;
    /** For the category filter, which replaced the sidebar tree. (F02.) */
    categories: Category[];
    /** Whether the optional AI mode exists at all, and what it did here. (F07.) */
    aiSearch: AiSearchState;
    /** Whether this user may upload at all; the actions are hidden otherwise. */
    canUpload: boolean;
    /** Open the destination picker for a files or a folder upload. (F04.) */
    onUploadFrom: (mode: 'files'|'folder') => void;
    files: PaginatedResult<MediaFile>;
    stats: Stats;
    filters: BrowseFilters;
    departments: Department[];
    currentUser: User;
    filterOwners: FilterOwner[];
    masterData: MasterDataMap;
    metadataSettings: MetadataSettings;
    savedSearches: SavedSearch[];
    quickViewCounts: QuickViewCounts;
    searchSettings: SearchSettings;
    simulatedRole: UserRole;
    selectedFiles: Set<number>;
    onFilterType: (type: string) => void;
    onFilterChange: (filters: Record<string, unknown>) => void;
    onSort: (sort: string) => void;
    onSelectAll: () => void;
    onToggleSelect: (id: number) => void;
    onToggleFavorite: (file: MediaFile) => void;
    onOpenPreview: (file: MediaFile) => void;
    onDownload: (file: MediaFile) => void;
    onOpenImage: (file: MediaFile) => void;
    onPageChange: (page: number) => void;
    onSaveSearch: (name: string) => void;
    onApplySavedSearch: (saved: SavedSearch) => void;
    onDeleteSavedSearch: (saved: SavedSearch) => void;
}

export function BrowsePanelSkeleton({ active }: { active: boolean }) {
    if (!active) return null;
    return <section className="module-panel active" id="browse-panel">
        <div className="page-title-section"><div style={{display:'flex',flexDirection:'column',gap:10}}><div className="skeleton" style={{width:300,height:32,borderRadius:'var(--radius-sm)'}}/><div className="skeleton" style={{width:220,height:16,borderRadius:'var(--radius-xs)'}}/></div></div>
        <div className="stats-grid">{[1,2,3].map(i=><div className="stat-card" key={i}><div style={{display:'flex',flexDirection:'column',gap:10}}><div className="skeleton" style={{width:110,height:12,borderRadius:'var(--radius-xs)'}}/><div className="skeleton" style={{width:80,height:28,borderRadius:'var(--radius-xs)'}}/></div><div className="skeleton" style={{width:48,height:48,borderRadius:'var(--radius-md)'}}/></div>)}</div>
        <div className="filter-bar"><div className="skeleton" style={{width:'100%',height:44,borderRadius:'var(--radius-md)'}}/></div>
        <div className="media-grid">{Array.from({length:8}).map((_,i)=><div className="media-card" key={i}><div className="card-preview-wrapper"><div className="skeleton" style={{position:'absolute',inset:0}}/></div><div className="card-details"><div className="skeleton" style={{height:16}}/><div className="skeleton" style={{height:12,width:'55%',marginTop:6}}/></div></div>)}</div>
    </section>;
}

function buildPageWindows(current:number,last:number):(number|'…')[]{
    if(last<=7)return Array.from({length:last},(_,i)=>i+1); const pages:(number|'…')[]=[]; const add=(n:number|'…')=>{if(pages[pages.length-1]!==n)pages.push(n)};
    add(1);if(current>3)add('…');for(let p=Math.max(2,current-1);p<=Math.min(last-1,current+1);p++)add(p);if(current<last-2)add('…');add(last);return pages;
}
function formatBytes(bytes:number){if(!bytes)return'0 B';const k=1024,s=['B','KB','MB','GB','TB'],i=Math.floor(Math.log(bytes)/Math.log(k));return parseFloat((bytes/Math.pow(k,i)).toFixed(1))+' '+s[i]}
const byParent=(items:MasterDataValue[]|undefined,parent:number|null|undefined)=> (items||[]).filter(x=>x.is_active&&(parent==null||x.parent_id===parent));

export default function BrowsePanel(p:Props){
    const {active,files,stats,filters,departments,currentUser,filterOwners,masterData,metadataSettings,savedSearches,quickViewCounts,searchSettings,simulatedRole,selectedFiles}=p;
    const t=useT();
    const [advancedOpen,setAdvancedOpen]=useState(false); const [saveName,setSaveName]=useState('');
    // The inactive guard sits below every hook. Returning early between hooks
    // made this component run two hooks when hidden and three when shown, so
    // moving between panels tripped React's hook-order check (#300/#310).
    const activeType=filters.type||'all';
    const filterTypes=[{key:'all',label:t('filters.all_files'),icon:null},{key:'image',label:t('filters.images'),icon:<Image size={14}/>},{key:'video',label:t('filters.videos'),icon:<Video size={14}/>},{key:'audio',label:t('filters.audio'),icon:<Music size={14}/>},{key:'model',label:t('filters.models'),icon:<Box size={14}/>},{key:'document',label:t('filters.documents'),icon:<FileText size={14}/>}];
    const typeLabel=filterTypes.find(ft=>ft.key===activeType)?.label||t('filters.all_files');
    let subtitle=filters.quick_view==='favorites'?t('browse.subtitle_favorites'):filters.quick_view==='recent'?t('browse.subtitle_recent'):t('browse.subtitle_default');
    if(filters.search)subtitle=t('browse.subtitle_search',{query:filters.search});
    else if(filters.subcategory_id&&filters.type)subtitle=t('browse.subtitle_in_subcategory',{type:typeLabel}); else if(filters.category_id&&filters.type)subtitle=t('browse.subtitle_in_category',{type:typeLabel}); else if(filters.type)subtitle=t('browse.subtitle_of_type',{type:typeLabel.toLowerCase()});

    const countries=byParent(masterData.country,undefined), states=byParent(masterData.state,filters.country_id), cities=byParent(masterData.city,filters.state_id), mandirs=byParent(masterData.mandir,filters.city_id);
    const years=Array.from({length:Math.max(0,metadataSettings.years_max-metadataSettings.years_min+1)},(_,i)=>metadataSettings.years_max-i);
    const pageWindows=buildPageWindows(files.current_page,files.last_page);
    const activeFilterEntries=useMemo(()=>{
        const masterName=(type:keyof MasterDataMap,id:unknown)=>masterData[type]?.find(x=>x.id===Number(id))?.name||String(id??'');
        const entries:{key:keyof BrowseFilters;label:string;value:string}[]=[];
        const add=(key:keyof BrowseFilters,label:string,value?:string)=>{const raw=filters[key];if(raw!==undefined&&raw!==null&&raw!=='')entries.push({key,label,value:value||String(raw)})};
        add('department_id','Department',departments.find(x=>x.id===Number(filters.department_id))?.name);
        add('access_policy','Access',filters.access_policy?String(filters.access_policy).replace(/^./,c=>c.toUpperCase()):undefined);
        add('year','Year'); add('country_id','Country',masterName('country',filters.country_id)); add('state_id','State',masterName('state',filters.state_id)); add('city_id','City',masterName('city',filters.city_id)); add('mandir_id','Mandir',masterName('mandir',filters.mandir_id));
        add('event_id','Event',masterName('event',filters.event_id)); add('person_id','Person',masterName('person',filters.person_id)); add('language_id','Language',masterName('language',filters.language_id)); add('media_type_id','Media Type',masterName('media_type',filters.media_type_id));
        add('source_type','Source'); add('asset_status','Status'); add('uploaded_by','Uploader',filterOwners.find(x=>x.id===Number(filters.uploaded_by))?.name); add('date_from','From'); add('date_to','To');
        return entries;
    },[filters,departments,masterData,filterOwners]);
    if(!active)return null;
    const clearKeys={department_id:undefined,access_policy:undefined,year:undefined,country_id:undefined,state_id:undefined,city_id:undefined,mandir_id:undefined,event_id:undefined,person_id:undefined,language_id:undefined,media_type_id:undefined,source_type:undefined,asset_status:undefined,uploaded_by:undefined,date_from:undefined,date_to:undefined,quick_view:undefined};

    return <section className="module-panel active" id="browse-panel">
        <div className="page-title-section"><div><h1 className="page-title"><Search size={28} style={{color:'var(--color-primary)'}}/><span>{t('browse.title')}</span></h1><p className="page-subtitle">{subtitle}</p></div></div>
        <div className="stats-grid">
            <div className="stat-card"><div className="stat-info"><span className="stat-label">{t('browse.total_storage')}</span><span className="stat-value">{formatBytes(stats.total_size)}</span></div><div className="stat-icon-wrapper"><Database size={22}/></div></div>
            <div className="stat-card"><div className="stat-info"><span className="stat-label">{t('browse.total_files')}</span><span className="stat-value">{stats.total_files.toLocaleString()}</span></div><div className="stat-icon-wrapper accent"><Files size={22}/></div></div>
            <div className="stat-card"><div className="stat-info"><span className="stat-label">{t('browse.current_role')}</span><span className="stat-value" style={{fontSize:16,textTransform:'capitalize'}}>{t('roles.'+simulatedRole)}</span></div><div className="stat-icon-wrapper success"><Shield size={22}/></div></div>
        </div>

        <div className="discovery-toolbar">
            <div className="quick-view-group">
                <button className={`filter-chip${!filters.quick_view?' active':''}`} onClick={()=>p.onFilterChange({quick_view:undefined})}><Files size={14}/> {t('browse.all')}</button>
                <button className={`filter-chip${filters.quick_view==='favorites'?' active':''}`} onClick={()=>p.onFilterChange({quick_view:'favorites'})}><Star size={14}/> {t('browse.favorites')} <span className="chip-count">{quickViewCounts.favorites}</span></button>
                <button className={`filter-chip${filters.quick_view==='recent'?' active':''}`} onClick={()=>p.onFilterChange({quick_view:'recent'})}><Clock3 size={14}/> {t('browse.recently_viewed')} <span className="chip-count">{quickViewCounts.recent}</span></button>
            </div>
            <div className="search-scope-group" title={t('browse.scope_help')}>
                <span className="filter-label">{t('browse.scope')}</span>
                <button className={`scope-btn${(filters.scope||'everywhere')==='everywhere'?' active':''}`} onClick={()=>p.onFilterChange({scope:'everywhere',department_id:undefined})}>{t('browse.everywhere')}</button>
                <button className={`scope-btn${filters.scope==='current_department'?' active':''}`} disabled={!currentUser.department_id} onClick={()=>p.onFilterChange({scope:'current_department',department_id:undefined})}>{t('browse.current_department')}{currentUser.department?.name?` · ${currentUser.department.name}`:''}</button>
            </div>
        </div>

        <div className="saved-search-bar">
            <div className="saved-search-select-wrap"><Save size={15}/><select className="sort-select" value="" onChange={e=>{const s=savedSearches.find(x=>x.id===Number(e.target.value));if(s)p.onApplySavedSearch(s)}}><option value="">{t('browse.apply_saved_search')}</option>{savedSearches.map(s=><option key={s.id} value={s.id}>{s.name}</option>)}</select></div>
            <div className="saved-search-create"><input className="compact-input" value={saveName} maxLength={120} placeholder={t('browse.name_current_search')} onChange={e=>setSaveName(e.target.value)}/><button className="btn btn-secondary" disabled={!saveName.trim()} onClick={()=>{p.onSaveSearch(saveName.trim());setSaveName('')}}><Save size={14}/> {t('browse.save')}</button></div>
            {savedSearches.length>0&&<details className="saved-search-manage"><summary>{t('browse.manage_saved',{count:savedSearches.length})}</summary><div className="saved-search-menu">{savedSearches.map(s=><div className="saved-search-row" key={s.id}><button onClick={()=>p.onApplySavedSearch(s)}>{s.name}</button><button className="icon-danger" title={t('browse.delete_saved')} onClick={()=>p.onDeleteSavedSearch(s)}><Trash2 size={14}/></button></div>)}</div></details>}
        </div>

        <div className="filter-bar discovery-filter-bar">
            <div className="filter-left">{filterTypes.map(ft=><button key={ft.key} className={`filter-chip${activeType===ft.key?' active':''}`} onClick={()=>p.onFilterType(ft.key)}>{ft.icon}{ft.label}</button>)}</div>
            <div className="filter-right">
                {searchSettings.department_filter&&filters.scope!=='current_department'&&<select className="sort-select" value={filters.department_id||''} onChange={e=>p.onFilterChange({department_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.all_departments')}</option>{departments.filter(d=>d.is_active).map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select>}
                <select className="sort-select" value={filters.access_policy||''} onChange={e=>p.onFilterChange({access_policy:e.target.value||undefined})}><option value="">{t('filters.all_policies')}</option><option value="public">{t('policy.public')}</option><option value="protected">{t('policy.protected')}</option><option value="private">{t('policy.private')}</option></select>
                <button className={`btn btn-secondary${advancedOpen?' active':''}`} onClick={()=>setAdvancedOpen(x=>!x)}><SlidersHorizontal size={15}/> {t('browse.advanced_filters')}</button>
                {/* The optional AI mode. Shown only where an administrator has
                    configured it, off on every query until it is asked for, and
                    it never replaces the native search. (Review F07.) */}
                {p.aiSearch.available&&<button type="button" title={t('browse.ai_mode_hint')}
                    className={`btn btn-secondary${filters.ai?' active':''}`}
                    onClick={()=>p.onFilterChange({ai:filters.ai?undefined:'1'})}>
                    <Sparkles size={15}/> {t('browse.ai_mode')}</button>}
                <select className="sort-select" value={filters.sort||(filters.search&&searchSettings.best_match_sort?'best':'newest')} onChange={e=>p.onSort(e.target.value)}>{filters.search&&searchSettings.best_match_sort&&<option value="best">{t('sort.best_match')}</option>}<option value="newest">{t('sort.newest')}</option><option value="updated">{t('sort.recently_updated')}</option><option value="oldest">{t('sort.oldest')}</option><option value="name_asc">{t('sort.name_asc')}</option><option value="name_desc">{t('sort.name_desc')}</option><option value="size_desc">{t('sort.largest')}</option></select>
                <button className="btn btn-secondary" onClick={p.onSelectAll}>{t('browse.select_all')}</button>
                {/* Upload from the main page. The destination is asked for first,
                    so nothing lands in an unrelated root. (Review F04.) */}
                {p.canUpload&&<><button className="btn btn-primary" onClick={()=>p.onUploadFrom('files')}><UploadCloud size={15}/> {t('upload.files_action')}</button>
                <button className="btn btn-secondary" onClick={()=>p.onUploadFrom('folder')}><FolderUp size={15}/> {t('upload.folder_action')}</button></>}
            </div>
        </div>

        {advancedOpen&&<div className="advanced-filter-panel">
            <div className="advanced-filter-header"><div><strong>{t('browse.advanced_filters')}</strong><span>{t('browse.combine_help')}</span></div><button className="icon-btn" onClick={()=>setAdvancedOpen(false)}><X size={16}/></button></div>
            <div className="advanced-filter-grid">
                {/* Category is a metadata filter now, not a second navigation
                    tree in the sidebar. (Review F02.) */}
                <label>{t('fields.category')}<select value={filters.category_id||''} onChange={e=>p.onFilterChange({category_id:e.target.value?Number(e.target.value):undefined,subcategory_id:undefined})}><option value="">{t('filters.any_category')}</option>{p.categories.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
                <label>{t('fields.subcategory')}<select value={filters.subcategory_id||''} disabled={!filters.category_id} onChange={e=>p.onFilterChange({subcategory_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_subcategory')}</option>{(p.categories.find(c=>c.id===Number(filters.category_id))?.subcategories||[]).map(sub=><option key={sub.id} value={sub.id}>{sub.name}</option>)}</select></label>
                <label>{t('fields.year')}<select value={filters.year||''} onChange={e=>p.onFilterChange({year:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_year')}</option>{years.map(y=><option key={y} value={y}>{y}</option>)}</select></label>
                <label>{t('fields.country')}<select value={filters.country_id||''} onChange={e=>p.onFilterChange({country_id:e.target.value?Number(e.target.value):undefined,state_id:undefined,city_id:undefined,mandir_id:undefined})}><option value="">{t('filters.any_country')}</option>{countries.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.state')}<select value={filters.state_id||''} disabled={!filters.country_id} onChange={e=>p.onFilterChange({state_id:e.target.value?Number(e.target.value):undefined,city_id:undefined,mandir_id:undefined})}><option value="">{t('filters.any_state')}</option>{states.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.city')}<select value={filters.city_id||''} disabled={!filters.state_id} onChange={e=>p.onFilterChange({city_id:e.target.value?Number(e.target.value):undefined,mandir_id:undefined})}><option value="">{t('filters.any_city')}</option>{cities.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.mandir')}<select value={filters.mandir_id||''} disabled={!filters.city_id} onChange={e=>p.onFilterChange({mandir_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_mandir')}</option>{mandirs.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.event')}<select value={filters.event_id||''} onChange={e=>p.onFilterChange({event_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_event')}</option>{byParent(masterData.event,undefined).map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.person')}<select value={filters.person_id||''} onChange={e=>p.onFilterChange({person_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_person')}</option>{byParent(masterData.person,undefined).map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.language')}<select value={filters.language_id||''} onChange={e=>p.onFilterChange({language_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_language')}</option>{byParent(masterData.language,undefined).map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.media_type')}<select value={filters.media_type_id||''} onChange={e=>p.onFilterChange({media_type_id:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_media_type')}</option>{byParent(masterData.media_type,undefined).map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.uploaded_by')}<select value={filters.uploaded_by||''} onChange={e=>p.onFilterChange({uploaded_by:e.target.value?Number(e.target.value):undefined})}><option value="">{t('filters.any_uploader')}</option>{filterOwners.map(x=><option key={x.id} value={x.id}>{x.name}</option>)}</select></label>
                <label>{t('fields.source')}<select value={filters.source_type||''} onChange={e=>p.onFilterChange({source_type:e.target.value||undefined})}><option value="">{t('filters.any_source')}</option><option value="local">{t('source.local')}</option><option value="nas">{t('source.nas')}</option><option value="google-drive">{t('source.google-drive')}</option><option value="youtube">{t('source.youtube')}</option></select></label>
                <label>{t('fields.status')}<select value={filters.asset_status||''} onChange={e=>p.onFilterChange({asset_status:e.target.value||undefined})}><option value="">{t('filters.any_status')}</option><option value="active">{t('status.active')}</option><option value="draft">{t('status.draft')}</option><option value="review">{t('status.review')}</option><option value="approved">{t('status.approved')}</option><option value="published">{t('status.published')}</option><option value="archived">{t('status.archived')}</option><option value="inactive">{t('status.inactive')}</option><option value="broken">{t('status.broken')}</option></select></label>
                <label>{t('filters.uploaded_from')}<input type="date" value={filters.date_from||''} onChange={e=>p.onFilterChange({date_from:e.target.value||undefined})}/></label>
                <label>{t('filters.uploaded_to')}<input type="date" value={filters.date_to||''} onChange={e=>p.onFilterChange({date_to:e.target.value||undefined})}/></label>
            </div>
            <div className="advanced-filter-footer"><button className="btn btn-secondary" onClick={()=>p.onFilterChange(clearKeys)}><RotateCcw size={14}/> {t('browse.clear_metadata_filters')}</button></div>
        </div>}

        {p.aiSearch.requested&&<div className="admin-guide" style={{marginBottom:10}}>
            <Sparkles size={14} style={{verticalAlign:-2,marginRight:6}}/>
            {p.aiSearch.used?t('browse.ai_used',{terms:p.aiSearch.terms.join(', ')}):(p.aiSearch.note||t('browse.ai_not_used'))}
        </div>}
        {(activeFilterEntries.length>0||filters.quick_view)&&<div className="active-filter-strip"><span>{t('browse.active_label')}</span>{filters.quick_view&&<button onClick={()=>p.onFilterChange({quick_view:undefined})}>{filters.quick_view==='favorites'?t('browse.favorites'):t('browse.recently_viewed')} <X size={12}/></button>}{activeFilterEntries.map(item=><button key={String(item.key)} onClick={()=>p.onFilterChange({[item.key]:undefined})}>{item.label}: {item.value} <X size={12}/></button>)}<button className="clear-all" onClick={()=>p.onFilterChange(clearKeys)}>{t('browse.clear_all')}</button></div>}

        <div className="media-grid">{files.data.length===0?<div className="search-empty-state"><Search size={48}/><h3>{t('browse.no_matching_files')}</h3><p>{t('browse.try_broader')}</p><button className="btn btn-secondary" onClick={()=>p.onFilterChange({...clearKeys,search:undefined,type:undefined,scope:'everywhere'})}><RotateCcw size={14}/> {t('browse.reset_search')}</button></div>:files.data.map(file=><MediaCard key={file.id} file={file} isSelected={selectedFiles.has(file.id)} onSelect={()=>p.onToggleSelect(file.id)} onFavorite={()=>p.onToggleFavorite(file)} onOpen={()=>p.onOpenPreview(file)} onDownload={()=>p.onDownload(file)} onOpenImage={()=>p.onOpenImage(file)}/>)}</div>

        {files.last_page>1&&<div className="pagination-bar"><span className="pagination-info">{t('browse.showing_range',{from:files.from??0,to:files.to??0,total:files.total.toLocaleString()})}</span><div className="pagination-controls"><button className="pagination-btn" disabled={files.current_page===1} onClick={()=>p.onPageChange(files.current_page-1)}>{t('browse.prev')}</button>{pageWindows.map((n,i)=>n==='…'?<span key={`e${i}`} className="pagination-ellipsis">…</span>:<button key={n} className={`pagination-btn${n===files.current_page?' active':''}`} onClick={()=>p.onPageChange(n as number)}>{n}</button>)}<button className="pagination-btn" disabled={files.current_page===files.last_page} onClick={()=>p.onPageChange(files.current_page+1)}>{t('browse.next')}</button></div></div>}
    </section>;
}
