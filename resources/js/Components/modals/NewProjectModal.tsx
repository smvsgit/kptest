import { useCallback, useEffect, useState } from 'react';
import { FolderTree, X } from 'lucide-react';
import { useT } from '../../i18n';

interface Template { id: number; name: string; description: string | null }

interface Props {
    /** Where the new tree is created. Null is the library root. */
    parentId: number | null;
    departmentId: number | null;
    onCreated: (message: string) => void;
    onClose: () => void;
    onError: (message: string) => void;
}

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

type PreviewNode = { name: string; role: string | null; children: PreviewNode[] };

/**
 * Start a project from a template (F28).
 *
 * The variables are filled in here; the preview comes from the server, run
 * through the same code that will create the folders. Nobody has to trust a
 * description of what will happen - they can read the tree first.
 */
export default function NewProjectModal({ parentId, departmentId, onCreated, onClose, onError }: Props) {
    const t = useT();
    const [templates, setTemplates] = useState<Template[]>([]);
    const [chosen, setChosen] = useState<number | null>(null);
    const [vars, setVars] = useState({ year: String(new Date().getFullYear()), project: '', department: '', azure_id: '', scenes: '', stages: '' });
    const [preview, setPreview] = useState<{ tree: PreviewNode[]; count: number } | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        void (async () => {
            const r = await fetch('/folders/templates/available', { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const data = await r.json();
            setTemplates(data.templates || []);
            if (data.templates?.length === 1) setChosen(data.templates[0].id);
        })();
    }, []);

    const refresh = useCallback(async (id: number) => {
        const r = await fetch(`/folders/templates/${id}/preview`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify({ variables: vars }),
        });
        setPreview(r.ok ? await r.json() : null);
    }, [vars]);

    useEffect(() => { if (chosen) void refresh(chosen); }, [chosen, refresh]);

    const create = async () => {
        if (!chosen) return;
        setBusy(true);
        try {
            const r = await fetch(`/folders/templates/${chosen}/apply`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ parent_id: parentId, department_id: departmentId, variables: vars }),
            });
            const data = await r.json().catch(() => ({}));
            if (r.ok) onCreated(data.message || t('templates.applied'));
            else onError(data.message || t('common.error'));
        } finally { setBusy(false); }
    };

    const rows = (nodes: PreviewNode[], depth = 0): JSX.Element[] => nodes.flatMap((node, index) => [
        <div key={`${depth}-${index}-${node.name}`} className="setting-help" style={{ marginInlineStart: depth * 16 }}>
            <FolderTree size={11} /> {node.name}{node.role ? ' · ' + t('templates.role_' + node.role) : ''}
        </div>,
        ...rows(node.children || [], depth + 1),
    ]);

    const field = (key: keyof typeof vars, label: string, lines = 0) => <div className="form-group">
        <label className="form-label">{label}</label>
        {lines
            ? <textarea className="form-input" rows={lines} value={vars[key]} onChange={e => setVars({ ...vars, [key]: e.target.value })} />
            : <input className="form-input" value={vars[key]} onChange={e => setVars({ ...vars, [key]: e.target.value })} />}
    </div>;

    return <div className="modal-overlay active" onClick={e => e.target === e.currentTarget && onClose()}>
        <div className="modal-container" style={{ maxWidth: 640, width: '94vw', display: 'block' }}>
            <div className="modal-info-pane" style={{ width: '100%', maxHeight: '86vh', overflow: 'auto' }}>
                <div className="modal-header">
                    <h2 className="modal-title"><FolderTree size={20} /> {t('folders.new_project')}</h2>
                    <button className="modal-close-btn" onClick={onClose}><X size={20} /></button>
                </div>

                {!templates.length && <div className="admin-guide">{t('templates.none_yet')}</div>}

                {!!templates.length && <>
                    <div className="form-group">
                        <label className="form-label">{t('templates.title')}</label>
                        <select className="form-select" value={chosen ?? ''} onChange={e => setChosen(e.target.value ? Number(e.target.value) : null)}>
                            <option value="">—</option>
                            {templates.map(tpl => <option key={tpl.id} value={tpl.id}>{tpl.name}</option>)}
                        </select>
                        {chosen && <div className="setting-help">{templates.find(x => x.id === chosen)?.description || ''}</div>}
                    </div>

                    <div className="settings-grid">
                        {field('year', t('templates.var_year'))}
                        {field('project', t('templates.var_project'))}
                        {field('department', t('templates.var_department'))}
                        {field('azure_id', t('templates.var_azure'))}
                        {field('scenes', t('templates.var_scenes'), 3)}
                        {field('stages', t('templates.var_stages'), 3)}
                    </div>

                    {preview && <div className="admin-guide" style={{ marginTop: 10 }}>
                        <b>{t('templates.preview_title')}</b> · {t('templates.preview_count', { count: String(preview.count) })}
                        <div style={{ marginTop: 6 }}>{rows(preview.tree)}</div>
                    </div>}

                    <div style={{ display: 'flex', gap: 8, marginTop: 12 }}>
                        <button className="btn btn-primary" disabled={!chosen || busy || !preview?.count} onClick={() => void create()}>
                            {t('templates.apply')}
                        </button>
                        <button className="btn btn-secondary" onClick={onClose}>{t('common.cancel')}</button>
                    </div>
                </>}
            </div>
        </div>
    </div>;
}
