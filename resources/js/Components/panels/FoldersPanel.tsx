import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowLeft, ArrowRight, ArrowUp, RotateCw, Search, FolderPlus, UploadCloud, Pencil, Trash2,
    FolderInput, Tag, Globe2, ChevronRight, ChevronDown, Folder, FolderOpen, Image as ImageIcon,
    Video, Music, FileText, LayoutGrid, List, Columns3, X, Loader2,
    Download, Copy, Scissors, ClipboardPaste, Eye, FolderTree, CopyPlus, Share2,
} from 'lucide-react';
import type { MetadataFieldDefinition, AiTaggingState, AccessPolicy, Category, MasterDataMap, MetadataSettings, UploadSettings, User, VisibilityRole } from '../../types';
import { formatBytes } from '../../format';
import { getCsrf } from '../../upload';
import { useTx } from '../../i18n';
import FolderInspector from '../media/FolderInspector';
import FolderPickerModal from '../modals/FolderPickerModal';
import NewProjectModal from '../modals/NewProjectModal';
import FolderContextModal from '../modals/FolderContextModal';
import ShareModal from '../modals/ShareModal';

export interface FolderNode {
    id:number; parent_id:number|null; name:string; description:string|null;
    is_active:boolean; depth:number; file_count:number;
}
export interface FolderFile {
    id:number; name:string; type:'image'|'video'|'audio'|'model'|'document'; size:number;
    asset_status:string; access_policy:AccessPolicy; needs_metadata:boolean; created_at:string|null;
}
interface Props {
    active:boolean;
    currentUser:User;
    categories:Category[];
    masterData:MasterDataMap;
    metadataSettings:MetadataSettings;
    uploadSettings:UploadSettings;
    visibilityRoles:VisibilityRole[];
    canUpload:boolean;
    aiTagging:AiTaggingState;
    metadataFields:MetadataFieldDefinition[];
    /** Hand a batch to the shared upload tray, bound to a folder. */
    onUpload:(files:File[],folderId:number|null)=>void;
    /** Changes whenever a transfer finishes, wherever it was started. */
    uploadsFinished:number;
    /**
     * Open an asset in the portal's preview. The workspace does not carry its
     * own: it hands the id up and the one preview Browse uses opens over it.
     */
    onOpenFile:(id:number)=>void;
    onSuccess:(msg:string)=>void;
    onError:(msg:string)=>void;
}

/** What Cut or Copy is holding, until it is pasted somewhere. */
type Clipboard={ids:number[];mode:'cut'|'copy'}|null;
/** One row of the Recycle Bin. */
interface BinItem{id:number;name:string;type:string;size:number;department:string|null;current_version:number;deleted_at:string|null}
/** Which folder the picker is choosing, and what for. */
type Picker={kind:'move-files'|'copy-files'|'move-folder';folderId?:number}|null;
type ViewMode='icons'|'list'|'details';
type MenuState={x:number;y:number;kind:'folder'|'file'|'blank';folderId?:number;fileId?:number}|null;

/** Admins own the folder structure; operators organise what is inside it. */
const canAdminFolders=(role:string)=>role==='super-admin'||role==='department-admin';

const KIND_ICON={image:ImageIcon,video:Video,audio:Music,document:FileText} as const;

async function json(url:string,method='GET',body?:unknown){
    const r=await fetch(url,{
        method,
        headers:{'X-CSRF-TOKEN':getCsrf(),'Accept':'application/json',...(body?{'Content-Type':'application/json'}:{})},
        body:body?JSON.stringify(body):undefined,
    });
    const data=await r.json().catch(()=>({}));
    if(!r.ok)throw new Error(data.message||`HTTP ${r.status}`);
    return data;
}

export default function FoldersPanel(p:Props){
    const [folders,setFolders]=useState<FolderNode[]>([]);
    const [files,setFiles]=useState<FolderFile[]>([]);
    const [folderId,setFolderId]=useState<number|null>(null);
    const [departments,setDepartments]=useState<{id:number;name:string}[]>([]);
    const [departmentId,setDepartmentId]=useState<number|null>(null);
    const [loading,setLoading]=useState(false);
    const [expanded,setExpanded]=useState<Set<number>>(new Set());
    const [selected,setSelected]=useState<Set<number>>(new Set());
    const [selectedFolder,setSelectedFolder]=useState<number|null>(null);
    const [view,setView]=useState<ViewMode>('icons');
    const [filter,setFilter]=useState('');
    const [menu,setMenu]=useState<MenuState>(null);
    const [inspector,setInspector]=useState<'metadata'|'publish'|null>(null);
    // The template generator and the project-context editor (F28/F29).
    const [newProject,setNewProject]=useState(false);
    const [contextFor,setContextFor]=useState<number|null>(null);
    // Explicit sharing (F26): a folder or one asset.
    const [sharing,setSharing]=useState<{type:'file'|'folder';id:number;title:string}|null>(null);
    // Assets whose thumbnail has not been generated yet (or failed) show their
    // type icon rather than a blank frame.
    const [noThumb,setNoThumb]=useState<Set<number>>(new Set());
    const [history,setHistory]=useState<(number|null)[]>([null]);
    const [historyAt,setHistoryAt]=useState(0);
    const [clipboard,setClipboard]=useState<Clipboard>(null);
    const [picker,setPicker]=useState<Picker>(null);
    const [bin,setBin]=useState(false);
    const [binItems,setBinItems]=useState<BinItem[]>([]);
    const fileInput=useRef<HTMLInputElement>(null);
    const folderInput=useRef<HTMLInputElement>(null);

    const {t,tc}=useTx();
    const isAdmin=canAdminFolders(p.currentUser.role);

    const load=useCallback(async(target:number|null,department:number|null)=>{
        setLoading(true);
        try{
            const query=new URLSearchParams();
            if(target)query.set('folder_id',String(target));
            if(department)query.set('department_id',String(department));
            const data=await json(`/folders${query.toString()?`?${query}`:''}`);
            // The folder we were standing in has gone - deleted here or by
            // someone else. The server answers with the root instead of a 404
            // so the screen keeps working; say so and stop asking for it.
            if(data.vanished){p.onError(data.vanished);setFolderId(null);}
            setFolders(data.folders||[]);
            setFiles(data.files||[]);
            setDepartments(data.departments||[]);
            // The server decides which department a Super Admin lands in.
            setDepartmentId(data.department_id??null);
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.read_failed'));}
        finally{setLoading(false);}
    },[p]);

    const reload=useCallback(()=>load(folderId,departmentId),[load,folderId,departmentId]);

    useEffect(()=>{if(p.active)void load(folderId,departmentId);
        // departmentId is set from the response, so it must not re-trigger the load.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    },[p.active,folderId]);
    useEffect(()=>{setSelected(new Set());},[folderId]);
    // A transfer that finished anywhere - here or from Browse - may have
    // landed in the folder on screen, so the pane refreshes either way.
    useEffect(()=>{if(p.uploadsFinished&&p.active)void reload();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    },[p.uploadsFinished]);

    // One click anywhere else closes the context menu, as it does in Explorer.
    useEffect(()=>{
        if(!menu)return;
        const close=()=>setMenu(null);
        window.addEventListener('click',close);
        window.addEventListener('scroll',close,true);
        return()=>{window.removeEventListener('click',close);window.removeEventListener('scroll',close,true);};
    },[menu]);

    const foldersRef=useRef<FolderNode[]>([]);
    useEffect(()=>{foldersRef.current=folders;},[folders]);

    const byId=useMemo(()=>new Map(folders.map(f=>[f.id,f])),[folders]);
    const childrenOf=useCallback((parent:number|null)=>folders.filter(f=>f.parent_id===parent),[folders]);
    const current=folderId?byId.get(folderId)||null:null;

    // What Describe and Publish act on. A folder picked in this view wins over
    // the one we are standing in, so right-clicking a folder describes that
    // folder without first walking into it; a file selection wins over both,
    // which the inspector itself decides.
    const targetFolder=(selectedFolder?byId.get(selectedFolder)||null:null)||current;
    const canDescribe=selected.size>0||!!targetFolder;

    const trail=useMemo(()=>{
        const out:FolderNode[]=[];
        let node=current;
        let guard=0;
        while(node&&guard++<20){out.unshift(node);node=node.parent_id?byId.get(node.parent_id)||null:null;}
        return out;
    },[current,byId]);

    const navigate=useCallback((target:number|null)=>{
        setHistory(h=>{const next=h.slice(0,historyAt+1);next.push(target);return next;});
        setHistoryAt(i=>i+1);
        setFolderId(target);
        setSelectedFolder(null);
        setInspector(null);
        // Reveal where you landed: the tree opens every folder above it.
        if(target){
            setExpanded(prev=>{
                const next=new Set(prev);
                next.add(target);
                let node=foldersRef.current.find(f=>f.id===target);
                let guard=0;
                while(node?.parent_id&&guard++<20){
                    next.add(node.parent_id);
                    node=foldersRef.current.find(f=>f.id===node!.parent_id);
                }
                return next;
            });
        }
    },[historyAt]);

    const goHistory=(delta:number)=>{
        const at=historyAt+delta;
        if(at<0||at>=history.length)return;
        setHistoryAt(at);
        setFolderId(history[at]);
        setSelectedFolder(null);
    };

    const toggleExpand=(id:number)=>setExpanded(x=>{const n=new Set(x);n.has(id)?n.delete(id):n.add(id);return n;});

    const visibleFolders=useMemo(()=>{
        const q=filter.trim().toLowerCase();
        const kids=childrenOf(folderId);
        return q?kids.filter(f=>f.name.toLowerCase().includes(q)):kids;
    },[childrenOf,folderId,filter]);

    const visibleFiles=useMemo(()=>{
        const q=filter.trim().toLowerCase();
        return q?files.filter(f=>f.name.toLowerCase().includes(q)):files;
    },[files,filter]);

    const selectedFiles=useMemo(()=>visibleFiles.filter(f=>selected.has(f.id)),[visibleFiles,selected]);
    const draftCount=visibleFiles.filter(f=>f.needs_metadata).length;

    const clickFile=(e:React.MouseEvent,file:FolderFile)=>{
        setSelectedFolder(null);
        setSelected(prev=>{
            const next=new Set(prev);
            if(e.ctrlKey||e.metaKey){next.has(file.id)?next.delete(file.id):next.add(file.id);return next;}
            if(e.shiftKey&&prev.size){
                const ids=visibleFiles.map(f=>f.id);
                const last=ids.findIndex(id=>prev.has(id));
                const now=ids.indexOf(file.id);
                const [from,to]=last<now?[last,now]:[now,last];
                return new Set(ids.slice(from,to+1));
            }
            return new Set([file.id]);
        });
    };

    const createFolder=async()=>{
        const name=window.prompt(t('folders.prompt_new_folder'));
        if(!name?.trim())return;
        try{
            await json('/folders','POST',{name:name.trim(),parent_id:folderId,department_id:departmentId});
            p.onSuccess(t('folders.created'));
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.create_failed'));}
    };

    /**
     * Duplicate a folder tree: the master duplication F28 asked for.
     * Folders travel with their project roles and context; assets do not.
     */
    const duplicateFolder=async(id:number)=>{
        const node=byId.get(id);
        const name=window.prompt(t('templates.duplicate_name'),node?`${node.name} (2)`:'');
        if(!name?.trim())return;
        try{
            const r=await json(`/folders/${id}/duplicate`,'POST',{name:name.trim(),parent_id:node?.parent_id??null});
            p.onSuccess((r as {message?:string}).message||t('folders.created'));
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.create_failed'));}
    };

    const renameFolder=async(id:number)=>{
        const node=byId.get(id);
        const name=window.prompt(t('folders.prompt_rename'),node?.name||'');
        if(!name?.trim()||name===node?.name)return;
        try{
            await json(`/folders/${id}`,'PATCH',{name:name.trim()});
            p.onSuccess(t('folders.renamed'));
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.rename_failed'));}
    };

    const deleteFolder=async(id:number)=>{
        const node=byId.get(id);
        if(!window.confirm(t('folders.prompt_delete',{name:node?.name||''})))return;
        try{
            const data=await json(`/folders/${id}`,'DELETE');
            p.onSuccess(data.message||t('folders.deleted'));
            // Step up into the parent rather than standing in a folder that no
            // longer exists. Without this every later read asked the server for
            // a deleted id and came back "No query results for model".
            const inside=id===folderId||isAncestor(id,folderId);
            if(inside)navigate(data.parent_id??null);
            else await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.delete_failed'));}
    };

    /** Is `ancestor` somewhere above `node` in the tree? */
    const isAncestor=useCallback((ancestor:number,node:number|null):boolean=>{
        let at=node?byId.get(node)||null:null;
        let guard=0;
        while(at&&guard++<20){
            if(at.parent_id===ancestor)return true;
            at=at.parent_id?byId.get(at.parent_id)||null:null;
        }
        return false;
    },[byId]);

    /** The folder itself and everything under it - nowhere it may move into. */
    const subtreeOf=useCallback((id:number)=>{
        const out=new Set<number>([id]);
        let grew=true;
        while(grew){
            grew=false;
            for(const f of folders){
                if(f.parent_id!==null&&out.has(f.parent_id)&&!out.has(f.id)){out.add(f.id);grew=true;}
            }
        }
        return out;
    },[folders]);

    const moveFolder=async(id:number,parent:number|null)=>{
        if(id===parent)return p.onError(t('folders.move_into_self'));
        try{
            const data=await json(`/folders/${id}`,'PATCH',{parent_id:parent});
            p.onSuccess(data.message||t('folders.moved'));
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.move_failed'));}
    };

    const renameFile=async(id:number)=>{
        const file=files.find(f=>f.id===id);
        const name=window.prompt(t('folders.prompt_rename_file'),file?.name||'');
        if(!name?.trim()||name===file?.name)return;
        try{
            const data=await json(`/files/${id}/rename`,'PATCH',{name:name.trim()});
            p.onSuccess(data.message||t('folders.renamed_file'));
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.rename_failed'));}
    };

    const deleteFiles=async(ids:number[])=>{
        if(!ids.length)return;
        if(!window.confirm(t('folders.prompt_delete_files',{count:ids.length})))return;
        try{
            const data=await json('/files/bulk-delete','DELETE',{ids});
            p.onSuccess(data.message||t('folders.files_deleted'));
            setSelected(new Set());
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.delete_failed'));}
    };

    /**
     * One file downloads as itself; several are zipped by the server. Either
     * way the portal decides who may have it - these are the same routes the
     * preview and Browse use, and a refusal comes from there.
     */
    const downloadFiles=(ids:number[])=>{
        if(!ids.length)return;
        if(ids.length===1){window.location.href=`/files/${ids[0]}/download`;return;}
        const form=document.createElement('form');
        form.method='POST';
        form.action='/files/bulk-download';
        form.style.display='none';
        const csrf=document.createElement('input');
        csrf.name='_token';csrf.value=getCsrf();
        form.appendChild(csrf);
        for(const id of ids){
            const field=document.createElement('input');
            field.name='ids[]';field.value=String(id);
            form.appendChild(field);
        }
        document.body.appendChild(form);
        form.submit();
        form.remove();
    };

    const copySelection=async(target:number|null)=>{
        const ids=clipboard?.ids?.length?clipboard.ids:[...selected];
        if(!ids.length)return p.onError(t('folders.nothing_to_copy'));
        try{
            const data=await json('/folders/copy-files','POST',{media_ids:ids,folder_id:target});
            p.onSuccess(data.message);
            setSelected(new Set());
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.copy_failed'));}
    };

    /**
     * Cut or Copy holds a selection; Paste puts it somewhere. Cut moves the
     * asset — one asset, one history. Copy makes a second asset with its own
     * id, which the duplicate warning will rightly recognise as a duplicate.
     */
    const pasteInto=async(target:number|null)=>{
        if(!clipboard?.ids.length)return;
        const {ids,mode}=clipboard;
        setClipboard(null);
        const url=mode==='cut'?'/folders/move-files':'/folders/copy-files';
        try{
            const data=await json(url,'POST',{media_ids:ids,folder_id:target});
            p.onSuccess(data.message);
            if(mode==='cut')setSelected(new Set());
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t(mode==='cut'?'folders.move_failed':'folders.copy_failed'));}
    };

    const moveSelection=async(target:number|null)=>{
        if(!selected.size)return;
        try{
            const data=await json('/folders/move-files','POST',{media_ids:[...selected],folder_id:target});
            p.onSuccess(data.message);
            setSelected(new Set());
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.move_failed'));}
    };

    /**
     * Choosing where something goes is a list you point at, not a number you
     * type. This used to be a window.prompt listing every folder as "id — name".
     */
    const openPicker=(kind:'move-files'|'copy-files'|'move-folder',folder?:number)=>
        setPicker({kind,folderId:folder});

    // ------------------------------------------------------- the Recycle Bin

    /** Who may open the bin at all. The server decides again on every call. */
    const canSeeBin=p.currentUser.role==='super-admin'||p.currentUser.role==='department-admin';
    const canPurge=p.currentUser.role==='super-admin';

    const loadBin=useCallback(async()=>{
        try{
            const data=await json('/files/recycle-bin/items');
            setBinItems(data.items||[]);
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.bin_read_failed'));}
    },[p,t]);

    const restoreFromBin=async(item:BinItem)=>{
        try{
            const data=await json(`/files/recycle-bin/${item.id}/restore`,'POST');
            p.onSuccess(data.message||t('folders.restored'));
            await loadBin();
            await reload();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.restore_failed'));}
    };

    const purgeFromBin=async(item:BinItem)=>{
        if(!window.confirm(t('folders.prompt_purge',{name:item.name})))return;
        try{
            const data=await json(`/files/recycle-bin/${item.id}/permanent`,'DELETE');
            p.onSuccess(data.message||t('folders.purged'));
            await loadBin();
        }catch(e){p.onError(e instanceof Error?e.message:t('folders.purge_failed'));}
    };

    const onDropOnFolder=(target:number)=>{if(selected.size)void moveSelection(target);};

    const pickFiles=(mode:'files'|'folder')=>{
        if(mode==='folder')folderInput.current?.click();
        else fileInput.current?.click();
    };

    const queueUpload=(list:FileList|null)=>{
        if(!list?.length)return;
        p.onUpload(Array.from(list),folderId);
    };

    const treeNode=(node:FolderNode)=>{
        const kids=childrenOf(node.id);
        const open=expanded.has(node.id);
        return (
            <div key={node.id}>
                <button
                    className={`exp-node${folderId===node.id?' active':''}`}
                    style={{paddingLeft:4+node.depth*14}}
                    onClick={()=>navigate(node.id)}
                    onContextMenu={e=>{e.preventDefault();e.stopPropagation();setMenu({x:e.clientX,y:e.clientY,kind:'folder',folderId:node.id});}}
                    onDragOver={e=>{if(selected.size)e.preventDefault();}}
                    onDrop={e=>{e.preventDefault();onDropOnFolder(node.id);}}
                >
                    <span
                        className="twisty"
                        role="button"
                        tabIndex={-1}
                        onClick={e=>{e.stopPropagation();if(kids.length)toggleExpand(node.id);}}
                    >{kids.length?(open?<ChevronDown size={13}/>:<ChevronRight size={13}/>):null}</span>
                    {folderId===node.id?<FolderOpen size={15}/>:<Folder size={15}/>}
                    <span className="label">{node.name}</span>
                    {node.file_count>0&&<span className="count">{node.file_count}</span>}
                </button>
                {open&&kids.map(treeNode)}
            </div>
        );
    };

    if(!p.active)return null;

    return (
        <section className="module-panel active" id="folders-panel">
            <div className="page-title-section">
                <div>
                    <h1 className="page-title"><Folder size={28} style={{color:'var(--color-primary)'}}/><span>{t('folders.title')}</span></h1>
                    <p className="page-subtitle">{t('folders.subtitle')}</p>
                </div>
            </div>

            <div className={`exp-shell${inspector?' with-inspector':''}`}>
                <div className="explorer">

                    {/* command bar */}
                    <div className="exp-command">
                        {isAdmin&&<button className="exp-cmd primary" onClick={createFolder}><FolderPlus size={15}/> {t('folders.new_folder')}</button>}
                        {isAdmin&&<button className="exp-cmd" onClick={()=>setNewProject(true)}><FolderTree size={15}/> {t('folders.new_project')}</button>}
                        {p.canUpload&&<>
                            <button className="exp-cmd" onClick={()=>pickFiles('files')}><UploadCloud size={15}/> {t('folders.upload_files')}</button>
                            <button className="exp-cmd" onClick={()=>pickFiles('folder')}><FolderInput size={15}/> {t('folders.upload_folder')}</button>
                        </>}
                        <span className="exp-sep"/>
                        <button className="exp-cmd" disabled={!selected.size} onClick={()=>downloadFiles([...selected])}><Download size={15}/> {t('folders.download')}</button>
                        <button className="exp-cmd" disabled={!selected.size} onClick={()=>setClipboard({ids:[...selected],mode:'cut'})}><Scissors size={15}/> {t('folders.cut')}</button>
                        <button className="exp-cmd" disabled={!selected.size} onClick={()=>setClipboard({ids:[...selected],mode:'copy'})}><Copy size={15}/> {t('folders.copy')}</button>
                        <button className="exp-cmd" disabled={!clipboard} title={clipboard?undefined:t('folders.nothing_held')} onClick={()=>void pasteInto(folderId)}>
                            <ClipboardPaste size={15}/> {t('folders.paste')}{clipboard?` (${clipboard.ids.length})`:''}
                        </button>
                        <button className="exp-cmd" disabled={!selected.size} onClick={()=>openPicker('move-files')}><FolderInput size={15}/> {t('folders.move_to')}</button>
                        <button className="exp-cmd" disabled={selected.size!==1} onClick={()=>void renameFile([...selected][0])}><Pencil size={15}/> {t('folders.rename')}</button>
                        <button className="exp-cmd" disabled={!selected.size} onClick={()=>void deleteFiles([...selected])}><Trash2 size={15}/> {t('folders.delete')}</button>
                        <button className="exp-cmd" disabled={!canDescribe} title={canDescribe?undefined:t('folders.describe_needs_target')} onClick={()=>setInspector('metadata')}><Tag size={15}/> {t('folders.describe')}</button>
                        {isAdmin&&<button className="exp-cmd" disabled={!targetFolder} title={targetFolder?undefined:t('folders.publish_needs_folder')} onClick={()=>setInspector('publish')}><Globe2 size={15}/> {t('folders.publish_folder')}</button>}
                        <span className="exp-grow"/>
                        <button className="exp-cmd icon" title={t('folders.refresh')} onClick={()=>void reload()}>
                            {loading?<Loader2 size={15} className="spin"/>:<RotateCw size={15}/>}
                        </button>
                    </div>

                    {/* address bar */}
                    <div className="exp-address">
                        <button className="exp-nav-btn" title={t('folders.back')} disabled={historyAt===0} onClick={()=>goHistory(-1)}><ArrowLeft size={16}/></button>
                        <button className="exp-nav-btn" title={t('folders.forward')} disabled={historyAt>=history.length-1} onClick={()=>goHistory(1)}><ArrowRight size={16}/></button>
                        <button className="exp-nav-btn" title={t('folders.up_one_level')} disabled={!current} onClick={()=>navigate(current?.parent_id??null)}><ArrowUp size={16}/></button>
                        <div className="exp-crumbs">
                            <button className={`exp-crumb${!current?' current':''}`} onClick={()=>navigate(null)}>{t('folders.library')}</button>
                            {trail.map((node,i)=>(
                                <span key={node.id} style={{display:'inline-flex',alignItems:'center'}}>
                                    <ChevronRight size={12} className="exp-crumb-sep"/>
                                    <button
                                        className={`exp-crumb${i===trail.length-1?' current':''}`}
                                        onClick={()=>navigate(node.id)}
                                    >{node.name}</button>
                                </span>
                            ))}
                        </div>
                        <label className="exp-search">
                            <Search size={14} style={{color:'var(--text-muted)'}}/>
                            <input
                                id="folder-filter"
                                value={filter}
                                placeholder={current?t('folders.search_named_folder',{name:current.name}):t('folders.search_this_folder')}
                                onChange={e=>setFilter(e.target.value)}
                            />
                            {filter&&<button onClick={()=>setFilter('')} title={t('folders.clear')}><X size={13}/></button>}
                        </label>
                    </div>

                    {/* panes */}
                    <div className="exp-body">
                        <div className="exp-tree">
                            {departments.length>1&&(
                                <div className="form-group" style={{padding:'2px 4px 8px'}}>
                                    <label className="form-label" htmlFor="folder-department">{t('folders.department')}</label>
                                    <select
                                        id="folder-department"
                                        className="form-select"
                                        value={departmentId??''}
                                        onChange={e=>{
                                            const next=Number(e.target.value);
                                            setDepartmentId(next);
                                            setFolderId(null);
                                            setHistory([null]);
                                            setHistoryAt(0);
                                            void load(null,next);
                                        }}
                                    >
                                        {departments.map(d=><option key={d.id} value={d.id}>{d.name}</option>)}
                                    </select>
                                </div>
                            )}
                            <div className="exp-tree-group">{t('folders.group_folders')}</div>
                            <button
                                className={`exp-node${!folderId&&!bin?' active':''}`}
                                onClick={()=>{setBin(false);navigate(null);}}
                                onDragOver={e=>{if(selected.size)e.preventDefault();}}
                                onDrop={e=>{e.preventDefault();if(selected.size)void moveSelection(null);}}
                            >
                                <span className="twisty"/>
                                <Folder size={15}/>
                                <span className="label">{t('folders.library_root')}</span>
                            </button>
                            {childrenOf(null).map(treeNode)}

                            {/*
                              The Recycle Bin, where a file manager keeps it,
                              rather than four clicks deep in Settings. It shows
                              what this person may restore and nothing else -
                              a Department Admin sees their own department.
                            */}
                            {canSeeBin&&<button
                                className={`exp-node${bin?' active':''}`}
                                style={{marginTop:8}}
                                onClick={()=>{setBin(true);void loadBin();}}
                            >
                                <span className="twisty"/>
                                <Trash2 size={15}/>
                                <span className="label">{t('folders.recycle_bin')}</span>
                            </button>}
                        </div>

                        <div
                            className="exp-content"
                            onContextMenu={e=>{e.preventDefault();setMenu({x:e.clientX,y:e.clientY,kind:'blank'});}}
                            onClick={e=>{if(e.target===e.currentTarget){setSelected(new Set());setSelectedFolder(null);}}}
                        >
                            {bin&&<>
                                <div className="exp-group-head">
                                    <Trash2 size={12} className="caret"/> {t('folders.recycle_bin')}
                                    <span className="count">({binItems.length})</span>
                                </div>
                                <p className="setting-help" style={{padding:'4px 2px 10px'}}>{t('folders.bin_help')}</p>
                                {!binItems.length&&<p className="setting-help" style={{padding:'10px 2px'}}>{t('folders.bin_empty')}</p>}
                                <div className="exp-rows">
                                    {binItems.map(item=>(
                                        <div className="exp-row exp-cols-details" key={item.id}>
                                            <span className="name">
                                                {(()=>{const Icon=KIND_ICON[item.type as FolderFile['type']]||FileText;return <Icon size={15}/>;})()}
                                                <span>{item.name}</span>
                                            </span>
                                            <span className="muted col-hide">{item.department||'—'}</span>
                                            <span className="muted col-hide">
                                                {item.deleted_at?new Date(item.deleted_at).toLocaleString():'—'}
                                            </span>
                                            <span className="muted col-hide">{formatBytes(item.size)}</span>
                                            <span style={{display:'flex',gap:6}}>
                                                <button className="btn btn-secondary" onClick={()=>void restoreFromBin(item)}>
                                                    <RotateCw size={13}/> {t('folders.restore')}
                                                </button>
                                                {canPurge&&<button className="icon-btn danger" title={t('folders.purge')}
                                                    onClick={()=>void purgeFromBin(item)}><Trash2 size={15}/></button>}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            </>}

                            {!bin&&visibleFolders.length>0&&<>
                                <div className="exp-group-head"><ChevronDown size={12} className="caret"/> {t('folders.group_folders')} <span className="count">({visibleFolders.length})</span></div>
                                {view==='icons'?(
                                    <div className="exp-tiles">
                                        {visibleFolders.map(f=>(
                                            <button
                                                key={f.id}
                                                className={`exp-tile${selectedFolder===f.id?' selected':''}`}
                                                onClick={()=>setSelectedFolder(f.id)}
                                                onDoubleClick={()=>navigate(f.id)}
                                                onContextMenu={e=>{e.preventDefault();e.stopPropagation();setSelectedFolder(f.id);setMenu({x:e.clientX,y:e.clientY,kind:'folder',folderId:f.id});}}
                                                onDragOver={e=>{if(selected.size)e.preventDefault();}}
                                                onDrop={e=>{e.preventDefault();onDropOnFolder(f.id);}}
                                            >
                                                <span className="glyph"><Folder size={44}/></span>
                                                <span className="name">{f.name}</span>
                                                <span className="sub">{tc('folders.items',f.file_count)}</span>
                                            </button>
                                        ))}
                                    </div>
                                ):(
                                    <div className="exp-rows">
                                        {visibleFolders.map(f=>(
                                            <button
                                                key={f.id}
                                                className={`exp-row ${view==='details'?'exp-cols-details':'exp-cols-list'}${selectedFolder===f.id?' selected':''}`}
                                                onClick={()=>setSelectedFolder(f.id)}
                                                onDoubleClick={()=>navigate(f.id)}
                                                onContextMenu={e=>{e.preventDefault();e.stopPropagation();setSelectedFolder(f.id);setMenu({x:e.clientX,y:e.clientY,kind:'folder',folderId:f.id});}}
                                            >
                                                <span className="name"><Folder size={15} style={{color:'var(--color-primary)'}}/><span>{f.name}</span></span>
                                                {view==='details'&&<>
                                                    <span className="muted col-hide">{t('folders.file_folder')}</span>
                                                    <span className="muted col-hide">—</span>
                                                    <span className="muted col-hide">{f.file_count}</span>
                                                    <span className="muted col-hide"/>
                                                </>}
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </>}

                            {!bin&&<div className="exp-group-head"><ChevronDown size={12} className="caret"/> {t('folders.group_files')} <span className="count">({visibleFiles.length})</span></div>}

                            {!bin&&visibleFiles.length===0&&!loading&&(
                                <p className="setting-help" style={{padding:'14px 2px'}}>
                                    {filter?t('folders.no_match'):t('folders.empty_folder')}
                                </p>
                            )}

                            {!bin&&(view==='icons'?(
                                <div className="exp-tiles">
                                    {visibleFiles.map(f=>{
                                        const Icon=KIND_ICON[f.type]||FileText;
                                        return (
                                            <button
                                                key={f.id}
                                                className={`exp-tile${selected.has(f.id)?' selected':''}`}
                                                draggable
                                                onDragStart={()=>{if(!selected.has(f.id))setSelected(new Set([f.id]));}}
                                                onClick={e=>clickFile(e,f)}
                                                onDoubleClick={()=>p.onOpenFile(f.id)}
                                                onContextMenu={e=>{e.preventDefault();e.stopPropagation();if(!selected.has(f.id))setSelected(new Set([f.id]));setMenu({x:e.clientX,y:e.clientY,kind:'file',fileId:f.id});}}
                                            >
                                                <span className="glyph">
                                                    {f.type==='image'&&!noThumb.has(f.id)
                                                        ? <img
                                                            src={`/files/${f.id}/thumbnail`}
                                                            alt=""
                                                            loading="lazy"
                                                            onError={()=>setNoThumb(x=>new Set(x).add(f.id))}
                                                          />
                                                        : <Icon size={40}/>}
                                                </span>
                                                <span className="name">{f.name}</span>
                                                <span className="sub">
                                                    {f.needs_metadata&&<span className="exp-draft-dot" style={{display:'inline-block',marginRight:5}}/>}
                                                    {formatBytes(f.size)}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            ):(
                                <div className="exp-rows">
                                    {view==='details'&&(
                                        <div className="exp-row header exp-cols-details">
                                            <span>{t('folders.col_name')}</span>
                                            <span className="col-hide">{t('folders.col_type')}</span>
                                            <span className="col-hide">{t('folders.col_added')}</span>
                                            <span className="col-hide">{t('folders.col_size')}</span>
                                            <span>{t('folders.col_status')}</span>
                                        </div>
                                    )}
                                    {visibleFiles.map(f=>{
                                        const Icon=KIND_ICON[f.type]||FileText;
                                        return (
                                            <button
                                                key={f.id}
                                                className={`exp-row ${view==='details'?'exp-cols-details':'exp-cols-list'}${selected.has(f.id)?' selected':''}`}
                                                draggable
                                                onDragStart={()=>{if(!selected.has(f.id))setSelected(new Set([f.id]));}}
                                                onClick={e=>clickFile(e,f)}
                                                onDoubleClick={()=>p.onOpenFile(f.id)}
                                                onContextMenu={e=>{e.preventDefault();e.stopPropagation();if(!selected.has(f.id))setSelected(new Set([f.id]));setMenu({x:e.clientX,y:e.clientY,kind:'file',fileId:f.id});}}
                                            >
                                                <span className="name"><Icon size={15} style={{color:'var(--color-primary)'}}/><span>{f.name}</span></span>
                                                {view==='details'&&<>
                                                    <span className="muted col-hide">{f.type}</span>
                                                    <span className="muted col-hide">{f.created_at?new Date(f.created_at).toLocaleDateString():'—'}</span>
                                                    <span className="muted col-hide">{formatBytes(f.size)}</span>
                                                    <span><span className={`exp-status-chip ${f.needs_metadata?'draft':'active'}`}>{f.needs_metadata?'Draft':f.asset_status}</span></span>
                                                </>}
                                            </button>
                                        );
                                    })}
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* status bar */}
                    <div className="exp-status">
                        <span>{bin?tc('folders.items',binItems.length):tc('folders.items',visibleFolders.length+visibleFiles.length)}</span>
                        {selected.size>0&&<span>{t('folders.selected',{count:selected.size})}</span>}
                        {draftCount>0&&<span style={{color:'var(--color-warning)'}}>{t('folders.need_describing',{count:draftCount})}</span>}
                        <span className="view-toggle">
                            <button className={view==='icons'?'on':''} title={t('folders.view_icons')} onClick={()=>setView('icons')}><LayoutGrid size={14}/></button>
                            <button className={view==='list'?'on':''} title={t('folders.view_list')} onClick={()=>setView('list')}><List size={14}/></button>
                            <button className={view==='details'?'on':''} title={t('folders.view_details')} onClick={()=>setView('details')}><Columns3 size={14}/></button>
                        </span>
                    </div>
                </div>

                {inspector&&(
                    <FolderInspector aiTagging={p.aiTagging} metadataFields={p.metadataFields}
                        mode={inspector}
                        folder={targetFolder}
                        selectedFiles={selectedFiles}
                        categories={p.categories}
                        masterData={p.masterData}
                        metadataSettings={p.metadataSettings}
                        visibilityRoles={p.visibilityRoles}
                        canPublish={isAdmin}
                        onClose={()=>setInspector(null)}
                        onDone={async msg=>{p.onSuccess(msg);setInspector(null);await reload();}}
                        onError={p.onError}
                    />
                )}
            </div>

            {newProject&&<NewProjectModal
                parentId={folderId}
                departmentId={departmentId}
                onClose={()=>setNewProject(false)}
                onError={p.onError}
                onCreated={async msg=>{setNewProject(false);p.onSuccess(msg);await reload();}}
            />}

            {sharing&&<ShareModal
                type={sharing.type}
                id={sharing.id}
                title={sharing.title}
                onClose={()=>setSharing(null)}
                onError={p.onError}
            />}

            {contextFor!==null&&<FolderContextModal
                folderId={contextFor}
                folderName={byId.get(contextFor)?.name||''}
                onClose={()=>setContextFor(null)}
                onError={p.onError}
                onSaved={async msg=>{setContextFor(null);p.onSuccess(msg);await reload();}}
            />}

            {/* hidden pickers: one for loose files, one for a whole folder */}
            <input ref={fileInput} type="file" multiple hidden onChange={e=>{queueUpload(e.target.files);e.currentTarget.value='';}}/>
            <input
                ref={folderInput}
                type="file"
                multiple
                hidden
                // @ts-expect-error — directory pickers are not in the DOM typings yet
                webkitdirectory=""
                directory=""
                onChange={e=>{queueUpload(e.target.files);e.currentTarget.value='';}}
            />

            {menu&&(
                <div
                    className="exp-menu"
                    style={{left:Math.min(menu.x,window.innerWidth-240),top:Math.min(menu.y,window.innerHeight-280)}}
                    onClick={e=>e.stopPropagation()}
                >
                    {menu.kind==='folder'&&menu.folderId&&<>
                        <button onClick={()=>{navigate(menu.folderId!);setMenu(null);}}><FolderOpen size={14}/> {t('folders.open')}</button>
                        {isAdmin&&<button onClick={()=>{setMenu(null);void renameFolder(menu.folderId!);}}><Pencil size={14}/> {t('folders.rename')}</button>}
                        {isAdmin&&<button onClick={()=>{setMenu(null);openPicker('move-folder',menu.folderId!);}}><FolderInput size={14}/> {t('folders.move_folder')}</button>}
                        {isAdmin&&<button onClick={()=>{setMenu(null);void duplicateFolder(menu.folderId!);}}><CopyPlus size={14}/> {t('templates.duplicate')}</button>}
                        {isAdmin&&<button onClick={()=>{const id=menu.folderId!;setMenu(null);setContextFor(id);}}><FolderTree size={14}/> {t('templates.context_title')}</button>}
                        {isAdmin&&<button onClick={()=>{const id=menu.folderId!;const name=byId.get(id)?.name||'';setMenu(null);setSharing({type:'folder',id,title:name});}}><Share2 size={14}/> {t('sharing.share')}</button>}
                        {clipboard&&<button onClick={()=>{const target=menu.folderId!;setMenu(null);void pasteInto(target);}}>
                            <ClipboardPaste size={14}/> {t('folders.paste_into')}
                        </button>}
                        <hr/>
                        <button onClick={()=>{setSelectedFolder(menu.folderId!);setSelected(new Set());setInspector('metadata');setMenu(null);}}><Tag size={14}/> {t('folders.describe_folder')}</button>
                        {isAdmin&&<button onClick={()=>{setSelectedFolder(menu.folderId!);setSelected(new Set());setInspector('publish');setMenu(null);}}><Globe2 size={14}/> {t('folders.publish_folder_menu')}</button>}
                        <hr/>
                        {p.canUpload&&<button onClick={()=>{navigate(menu.folderId!);setMenu(null);pickFiles('files');}}><UploadCloud size={14}/> {t('folders.upload_into')}</button>}
                        {isAdmin&&<button className="danger" onClick={()=>{setMenu(null);void deleteFolder(menu.folderId!);}}><Trash2 size={14}/> {t('folders.delete')}</button>}
                    </>}
                    {menu.kind==='file'&&<>
                        <button onClick={()=>{setMenu(null);p.onOpenFile(menu.fileId!);}}><Eye size={14}/> {t('folders.open_file')}</button>
                        <button onClick={()=>{setMenu(null);downloadFiles(selected.size>1?[...selected]:[menu.fileId!]);}}>
                            <Download size={14}/> {selected.size>1?t('folders.download_selection',{count:selected.size}):t('folders.download')}
                        </button>
                        <hr/>
                        <button onClick={()=>{setMenu(null);setClipboard({ids:selected.size?[...selected]:[menu.fileId!],mode:'cut'});}}>
                            <Scissors size={14}/> {t('folders.cut')}
                        </button>
                        <button onClick={()=>{setMenu(null);setClipboard({ids:selected.size?[...selected]:[menu.fileId!],mode:'copy'});}}>
                            <Copy size={14}/> {t('folders.copy')}
                        </button>
                        <button onClick={()=>{setMenu(null);openPicker('move-files');}}><FolderInput size={14}/> {t('folders.move_to')}</button>
                        <button onClick={()=>{setMenu(null);openPicker('copy-files');}}><Copy size={14}/> {t('folders.copy_to')}</button>
                        <hr/>
                        <button onClick={()=>{setMenu(null);void renameFile(menu.fileId!);}}><Pencil size={14}/> {t('folders.rename')}</button>
                        <button onClick={()=>{setInspector('metadata');setMenu(null);}}><Tag size={14}/> {selected.size>1?t('folders.describe_selection',{count:selected.size}):t('folders.describe_one')}</button>
                        <button onClick={()=>{setMenu(null);void moveSelection(null);}}><ArrowUp size={14}/> {t('folders.move_to_root')}</button>
                        <button onClick={()=>{const id=menu.fileId!;const name=files.find(f=>f.id===id)?.name||'';setMenu(null);setSharing({type:'file',id,title:name});}}><Share2 size={14}/> {t('sharing.share')}</button>
                        <hr/>
                        <button className="danger" onClick={()=>{setMenu(null);void deleteFiles(selected.size?[...selected]:[menu.fileId!]);}}>
                            <Trash2 size={14}/> {selected.size>1?t('folders.delete_selection',{count:selected.size}):t('folders.delete')}
                        </button>
                    </>}
                    {menu.kind==='blank'&&<>
                        {isAdmin&&<button onClick={()=>{setMenu(null);void createFolder();}}><FolderPlus size={14}/> {t('folders.new_folder')}</button>}
                        {p.canUpload&&<>
                            <button onClick={()=>{setMenu(null);pickFiles('files');}}><UploadCloud size={14}/> {t('folders.upload_files')}</button>
                            <button onClick={()=>{setMenu(null);pickFiles('folder');}}><FolderInput size={14}/> {t('folders.upload_folder')}</button>
                        </>}
                        <hr/>
                        <button
                            disabled={!canDescribe}
                            title={canDescribe?undefined:t('folders.describe_needs_target')}
                            onClick={()=>{setInspector('metadata');setMenu(null);}}
                        ><Tag size={14}/> {selected.size?(selected.size>1?t('folders.describe_selection',{count:selected.size}):t('folders.describe_one')):t('folders.describe_folder')}</button>
                        {isAdmin&&<button
                            disabled={!targetFolder}
                            title={targetFolder?undefined:t('folders.publish_needs_folder')}
                            onClick={()=>{setInspector('publish');setMenu(null);}}
                        ><Globe2 size={14}/> {t('folders.publish_folder_menu')}</button>}
                        {clipboard&&<button onClick={()=>{setMenu(null);void pasteInto(folderId);}}>
                            <ClipboardPaste size={14}/> {clipboard.mode==='cut'
                                ?t('folders.paste_moved',{count:clipboard.ids.length})
                                :t('folders.paste_copied',{count:clipboard.ids.length})}
                        </button>}
                        <hr/>
                        <button onClick={()=>{setMenu(null);void reload();}}><RotateCw size={14}/> {t('folders.refresh')}</button>
                    </>}
                </div>
            )}

            {picker&&(
                <FolderPickerModal
                    folders={folders}
                    onClose={()=>setPicker(null)}
                    title={picker.kind==='move-folder'
                        ?t('folders.picker_move_folder',{name:byId.get(picker.folderId!)?.name||''})
                        :picker.kind==='copy-files'
                            ?t('folders.picker_copy_files',{count:selected.size})
                            :t('folders.picker_move_files',{count:selected.size})}
                    confirmLabel={picker.kind==='copy-files'?t('folders.copy_here'):t('folders.move_here')}
                    currentId={picker.kind==='move-folder'
                        ?(byId.get(picker.folderId!)?.parent_id??null)
                        :folderId}
                    // A folder cannot move into itself or into anything below it.
                    disabledIds={picker.kind==='move-folder'?subtreeOf(picker.folderId!):undefined}
                    onPick={target=>{
                        const choice=picker;
                        setPicker(null);
                        if(choice.kind==='move-folder')void moveFolder(choice.folderId!,target);
                        else if(choice.kind==='copy-files')void copySelection(target);
                        else void moveSelection(target);
                    }}
                />
            )}
        </section>
    );
}
