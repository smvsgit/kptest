import { useEffect, useState } from 'react';
import { FolderTree, X } from 'lucide-react';
import { useT } from '../../i18n';

interface Props {
    folderId: number;
    folderName: string;
    onSaved: (message: string) => void;
    onClose: () => void;
    onError: (message: string) => void;
}

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

const KEYS = ['year', 'project', 'azure_id', 'stage', 'scene'] as const;

type Values = Record<(typeof KEYS)[number], string>;

const EMPTY: Values = { year: '', project: '', azure_id: '', stage: '', scene: '' };

/**
 * What a folder tells the assets inside it (F29).
 *
 * A folder made from a template already carries this. An older tree can be
 * told the same thing here, without being rebuilt. Values that come from a
 * folder higher up are shown greyed with "inherited" beside them, so it is
 * clear what this folder is actually setting and what it is only passing on.
 */
export default function FolderContextModal({ folderId, folderName, onSaved, onClose, onError }: Props) {
    const t = useT();
    const [values, setValues] = useState<Values>(EMPTY);
    const [inherited, setInherited] = useState<Partial<Values>>({});
    const [role, setRole] = useState<string>('');
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        void (async () => {
            const r = await fetch(`/folders?folder_id=${folderId}`, { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const current = (await r.json()).current || {};
            const own: Partial<Values> = {};
            // The server sends the merged context plus which keys came from
            // above; what is left is what this folder sets itself.
            for (const key of KEYS) {
                const merged = current.context?.[key];
                if (merged !== undefined && current.inherited?.[key] === undefined) own[key] = String(merged);
            }
            setValues({ ...EMPTY, ...own });
            setInherited(current.inherited || {});
            setRole(current.role || '');
        })();
    }, [folderId]);

    const save = async () => {
        setBusy(true);
        try {
            const context: Record<string, string> = {};
            for (const key of KEYS) if (values[key].trim()) context[key] = values[key].trim();
            const r = await fetch(`/folders/${folderId}/context`, {
                method: 'PATCH',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ folder_role: role || null, context }),
            });
            const data = await r.json().catch(() => ({}));
            if (r.ok) onSaved(data.message || t('common.save'));
            else onError(data.message || t('common.error'));
        } finally { setBusy(false); }
    };

    return <div className="modal-overlay active" onClick={e => e.target === e.currentTarget && onClose()}>
        <div className="modal-container" style={{ maxWidth: 560, width: '94vw', display: 'block' }}>
            <div className="modal-info-pane" style={{ width: '100%', maxHeight: '82vh', overflow: 'auto' }}>
                <div className="modal-header">
                    <div>
                        <h2 className="modal-title"><FolderTree size={20} /> {t('templates.context_title')}</h2>
                        <p className="page-subtitle">{folderName}</p>
                    </div>
                    <button className="modal-close-btn" onClick={onClose}><X size={20} /></button>
                </div>

                <div className="setting-help">{t('templates.context_help')}</div>

                <div className="form-group" style={{ marginTop: 10 }}>
                    <label className="form-label">{t('templates.node_role')}</label>
                    <select className="form-select" value={role} onChange={e => setRole(e.target.value)}>
                        <option value="">{t('templates.role_none')}</option>
                        <option value="project">{t('templates.role_project')}</option>
                        <option value="stage">{t('templates.role_stage')}</option>
                        <option value="scene">{t('templates.role_scene')}</option>
                    </select>
                </div>

                <div className="settings-grid">
                    {KEYS.map(key => <div className="form-group" key={key}>
                        <label className="form-label">
                            {t('templates.context_' + key)}
                            {inherited[key] !== undefined && <span className="muted"> · {t('templates.context_inherited')}: {String(inherited[key])}</span>}
                        </label>
                        <input className="form-input" value={values[key]}
                            onChange={e => setValues({ ...values, [key]: e.target.value })} />
                    </div>)}
                </div>

                <div style={{ display: 'flex', gap: 8, marginTop: 12 }}>
                    <button className="btn btn-primary" disabled={busy} onClick={() => void save()}>{t('templates.context_save')}</button>
                    <button className="btn btn-secondary" onClick={onClose}>{t('common.cancel')}</button>
                </div>
            </div>
        </div>
    </div>;
}
