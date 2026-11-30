import { useMemo, useState } from 'react';
import { ChevronRight, FolderOpen, X } from 'lucide-react';
import { useT } from '../../i18n';

export interface PickerFolder { id:number; parent_id:number|null; name:string; depth:number; file_count:number; is_active:boolean }

interface Props {
    title:string;
    confirmLabel:string;
    folders:PickerFolder[];
    /** Where this sits now, shown above the list. Omit to leave it out. */
    currentId?:number|null;
    /** Destinations that would be invalid - a folder cannot move inside itself. */
    disabledIds?:Set<number>;
    /** Whether the library root is offered as a destination of its own. */
    allowRoot?:boolean;
    onPick:(folderId:number|null)=>void;
    onClose:()=>void;
}

/**
 * Choose a folder by pointing at it.
 *
 * Moving a file used to open a window.prompt that listed every folder as
 * "id — name" and asked the person to type the number back. With a few hundred
 * folders that is not a feature, it is a puzzle, and a user said so on
 * 28 November 2026. This is the same choice, made with the mouse.
 *
 * It picks from the tree the workspace has already loaded, so opening it costs
 * no request, and a destination that would be refused is shown disabled rather
 * than accepted and then rejected by the server.
 */
export default function FolderPickerModal(
    { title, confirmLabel, folders, currentId, disabledIds, allowRoot = true, onPick, onClose }: Props,
) {
    const t = useT();
    const [chosen, setChosen] = useState<number|null|undefined>(undefined);
    const [filter, setFilter] = useState('');

    const shown = useMemo(() => {
        const needle = filter.trim().toLowerCase();
        return folders.filter(f => f.is_active).filter(f => !needle || f.name.toLowerCase().includes(needle));
    }, [folders, filter]);

    const pathOf = (id:number|null):string => {
        if (id === null) return t('folders.library_root');
        const parts:string[] = [];
        let node = folders.find(f => f.id === id);
        let guard = 0;
        while (node && guard++ < 20) {
            parts.unshift(node.name);
            node = node.parent_id ? folders.find(f => f.id === node!.parent_id) : undefined;
        }
        return parts.join(' / ') || t('folders.library_root');
    };

    const picked = chosen !== undefined;

    return <div className="modal-overlay active" onClick={e => e.target === e.currentTarget && onClose()}>
        <div className="modal-container" style={{ maxWidth: 560, width: '94vw', display: 'block' }}>
            <div className="modal-info-pane" style={{ width: '100%', maxHeight: '82vh', overflow: 'auto' }}>
                <div className="modal-header">
                    <div>
                        <h2 className="modal-title"><FolderOpen size={20}/> {title}</h2>
                        {currentId !== undefined && (
                            <p className="page-subtitle">{t('folders.picker_currently')} {pathOf(currentId ?? null)}</p>
                        )}
                    </div>
                    <button className="modal-close-btn" onClick={onClose}><X size={20}/></button>
                </div>

                <div className="form-group">
                    <span className="form-label">{t('folders.picker_destination')}</span>
                    <input className="form-input" value={filter} onChange={e => setFilter(e.target.value)}
                        placeholder={t('folders.search_folders')} autoFocus/>
                </div>

                <div className="upload-destination-list">
                    {allowRoot && !filter.trim() && <button type="button"
                        className={`upload-destination-row${chosen === null ? ' active' : ''}`}
                        onClick={() => setChosen(null)}>
                        <FolderOpen size={14}/> {t('folders.library_root')}
                    </button>}

                    {shown.map(f => {
                        const blocked = disabledIds?.has(f.id) ?? false;
                        return <button type="button" key={f.id} disabled={blocked}
                            title={blocked ? t('folders.picker_blocked') : undefined}
                            className={`upload-destination-row${chosen === f.id ? ' active' : ''}`}
                            style={{ paddingLeft: 12 + (filter.trim() ? 0 : f.depth * 16), opacity: blocked ? .45 : 1 }}
                            onClick={() => setChosen(f.id)}>
                            <ChevronRight size={13}/> {f.name} <span className="muted">· {f.file_count}</span>
                        </button>;
                    })}

                    {!shown.length && <div className="setting-help">{t('folders.picker_none')}</div>}
                </div>

                <div className="admin-guide" style={{ marginTop: 12 }}>
                    {picked ? <><b>{t('folders.picker_chosen')}</b> {pathOf(chosen ?? null)}</> : t('folders.picker_pick_first')}
                </div>

                <div style={{ display: 'flex', gap: 8, marginTop: 12 }}>
                    <button className="btn btn-primary" disabled={!picked} onClick={() => onPick(chosen ?? null)}>
                        {confirmLabel}
                    </button>
                    <button className="btn btn-secondary" onClick={onClose}>{t('common.cancel')}</button>
                </div>
            </div>
        </div>
    </div>;
}
