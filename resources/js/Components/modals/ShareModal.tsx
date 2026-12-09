import { useEffect, useState } from 'react';
import { Share2, Trash2, X } from 'lucide-react';
import { useT } from '../../i18n';

interface Props {
    /** 'file' or 'folder'. A folder share reaches everything inside it. */
    type: 'file' | 'folder';
    id: number;
    title: string;
    onClose: () => void;
    onError: (message: string) => void;
}

type Share = {
    id: number; permission: string;
    user: { id: number; name: string; email: string } | null;
    group: { id: number; name: string } | null;
    expires_at: string | null; expired: boolean; note: string | null;
};

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

/**
 * Who this asset or folder is shared with (F26).
 *
 * The recipient is always a registered account or a group of them - there is
 * no link-to-anyone here, because the portal has no way to audit what it
 * cannot name. Permission is chosen explicitly, and 'nothing' is one of the
 * choices: it is how a folder share is cancelled for one file inside it.
 */
export default function ShareModal({ type, id, title, onClose, onError }: Props) {
    const t = useT();
    const [shares, setShares] = useState<Share[]>([]);
    const [search, setSearch] = useState('');
    const [people, setPeople] = useState<{ id: number; name: string; email: string }[]>([]);
    const [groups, setGroups] = useState<{ id: number; name: string }[]>([]);
    const [recipient, setRecipient] = useState('');
    const [permission, setPermission] = useState('view');
    const [expires, setExpires] = useState('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);

    const load = async () => {
        const r = await fetch(`/shares/${type}/${id}`, { headers: { Accept: 'application/json' } });
        if (r.ok) setShares((await r.json()).shares || []);
    };

    useEffect(() => { void load(); }, [type, id]);

    useEffect(() => {
        const handle = setTimeout(async () => {
            const r = await fetch('/shares/recipients?q=' + encodeURIComponent(search), { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const data = await r.json();
            setPeople(data.users || []);
            setGroups(data.groups || []);
        }, 250);
        return () => clearTimeout(handle);
    }, [search]);

    const add = async () => {
        if (!recipient) return;
        const [kind, value] = recipient.split(':');
        setBusy(true);
        try {
            const r = await fetch(`/shares/${type}/${id}`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({
                    user_id: kind === 'user' ? Number(value) : null,
                    user_group_id: kind === 'group' ? Number(value) : null,
                    permission, expires_at: expires || null, note: note || null,
                }),
            });
            if (r.ok) { setRecipient(''); setNote(''); setExpires(''); await load(); }
            else onError((await r.json().catch(() => ({}))).message || t('common.error'));
        } finally { setBusy(false); }
    };

    const revoke = async (shareId: number) => {
        setBusy(true);
        try {
            const r = await fetch(`/shares/${shareId}`, {
                method: 'DELETE',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            });
            if (r.ok) await load();
        } finally { setBusy(false); }
    };

    return <div className="modal-overlay active" onClick={e => e.target === e.currentTarget && onClose()}>
        <div className="modal-container" style={{ maxWidth: 580, width: '94vw', display: 'block' }}>
            <div className="modal-info-pane" style={{ width: '100%', maxHeight: '84vh', overflow: 'auto' }}>
                <div className="modal-header">
                    <div>
                        <h2 className="modal-title"><Share2 size={20} /> {t('sharing.title')}</h2>
                        <p className="page-subtitle">{title}</p>
                    </div>
                    <button className="modal-close-btn" onClick={onClose}><X size={20} /></button>
                </div>

                <div className="setting-help">{t('sharing.inherited_help')}</div>

                <div className="share-list" style={{ marginTop: 10 }}>
                    {shares.map(share => <div key={share.id} className="share-row">
                        <div>
                            <div className="setting-title">{share.user ? `${share.user.name} · ${share.user.email}` : share.group?.name}</div>
                            <div className="setting-help">
                                {t('sharing.permission_' + share.permission)}
                                {' · '}{share.expires_at ? share.expires_at.slice(0, 10) : t('sharing.no_expiry')}
                                {share.expired ? ' · ' + t('sharing.expired') : ''}
                                {share.note ? ' · ' + share.note : ''}
                            </div>
                        </div>
                        <button className="btn btn-secondary" disabled={busy} onClick={() => void revoke(share.id)}>
                            <Trash2 size={14} /> {t('sharing.revoke')}
                        </button>
                    </div>)}
                    {!shares.length && <div className="setting-help">{t('sharing.none_yet')}</div>}
                </div>

                <div className="settings-grid" style={{ marginTop: 12 }}>
                    <div className="form-group">
                        <label className="form-label">{t('sharing.recipient')}</label>
                        <input className="form-input" value={search} onChange={e => setSearch(e.target.value)}
                            placeholder={t('sharing.search_people')} />
                        <select className="form-select" value={recipient} onChange={e => setRecipient(e.target.value)}>
                            <option value="">—</option>
                            {people.map(p => <option key={'u' + p.id} value={'user:' + p.id}>{p.name} · {p.email}</option>)}
                            {groups.map(g => <option key={'g' + g.id} value={'group:' + g.id}>{g.name}</option>)}
                        </select>
                    </div>
                    <div className="form-group">
                        <label className="form-label">{t('sharing.permission')}</label>
                        <select className="form-select" value={permission} onChange={e => setPermission(e.target.value)}>
                            <option value="view">{t('sharing.permission_view')}</option>
                            <option value="download">{t('sharing.permission_download')}</option>
                            <option value="none">{t('sharing.permission_none')}</option>
                        </select>
                    </div>
                    <div className="form-group">
                        <label className="form-label">{t('sharing.expires')}</label>
                        <input className="form-input" type="date" value={expires} onChange={e => setExpires(e.target.value)} />
                    </div>
                    <div className="form-group">
                        <label className="form-label">{t('sharing.note')}</label>
                        <input className="form-input" value={note} onChange={e => setNote(e.target.value)} />
                    </div>
                </div>

                <div style={{ display: 'flex', gap: 8, marginTop: 12 }}>
                    <button className="btn btn-primary" disabled={!recipient || busy} onClick={() => void add()}>{t('sharing.share')}</button>
                    <button className="btn btn-secondary" onClick={onClose}>{t('common.cancel')}</button>
                </div>
            </div>
        </div>
    </div>;
}
