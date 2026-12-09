import { useCallback, useEffect, useState } from 'react';
import { FolderSearch, Plus, Trash2, RefreshCw, AlertTriangle } from 'lucide-react';
import { useT } from '../../i18n';

/**
 * Approved connector folders (F27).
 *
 * A scope is one folder somebody approved, and the screen says so in those
 * words rather than calling it a sync. Indexing is explicit, the item count
 * and the last run are shown, and withdrawing an approval warns that the
 * index goes with it - because that is the thing an administrator needs to
 * know before clicking, not afterwards.
 */

type Scope = {
    id: number; connection_id: number; connection: string | null; type: string | null;
    remote_id: string; name: string; path: string | null;
    include_in_search: boolean; is_active: boolean; item_count: number;
    last_indexed_at: string | null; last_error: string | null;
};

type Connection = { id: number; name: string; type: string; is_active: boolean };

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

export default function ConnectorScopesPanel() {
    const t = useT();
    const [scopes, setScopes] = useState<Scope[]>([]);
    const [connections, setConnections] = useState<Connection[]>([]);
    const [draft, setDraft] = useState<{ integration_connection_id: string; remote_id: string; name: string } | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');

    const load = useCallback(async () => {
        const r = await fetch('/settings/connector-scopes', { headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const data = await r.json();
        setScopes(data.scopes || []);
        setConnections(data.connections || []);
    }, []);

    useEffect(() => { void load(); }, [load]);

    const send = async (url: string, method: string, body?: unknown) => {
        setBusy(true);
        try {
            const r = await fetch(url, {
                method,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            const data = await r.json().catch(() => ({}));
            if (typeof data.indexed === 'number') {
                setMessage(t('scopes.indexed', { count: String(data.indexed) }) + (data.truncated ? ' ' + t('scopes.truncated') : '') + (data.error ? ' ' + data.error : ''));
            } else {
                setMessage(data.message || (r.ok ? '' : t('common.error')));
            }
            if (r.ok) await load();
            return r.ok;
        } finally { setBusy(false); }
    };

    return <div className="settings-section" id="connector-scopes">
        <div className="setting-title"><FolderSearch size={16} /> {t('scopes.title')}</div>
        <div className="setting-help">{t('scopes.guide')}</div>
        {message && <div className="admin-guide" style={{ marginTop: 8 }}>{message}</div>}

        <div className="scope-list" style={{ marginTop: 12 }}>
            {scopes.map(scope => <div key={scope.id} className="scope-row">
                <div>
                    <div className="setting-title">
                        {scope.name}{scope.is_active ? '' : ' · ' + t('common.inactive')}
                    </div>
                    <div className="setting-help">
                        {scope.connection} · {scope.path || scope.remote_id} · {t('scopes.items', { count: String(scope.item_count) })}
                        {' · '}{scope.last_indexed_at ? t('scopes.last_indexed') + ' ' + scope.last_indexed_at.slice(0, 16).replace('T', ' ') : t('scopes.never_indexed')}
                    </div>
                    {scope.last_error && <div className="setting-help ai-warn"><AlertTriangle size={11} /> {scope.last_error}</div>}
                    <label className="setting-help" style={{ display: 'block', marginTop: 4 }}>
                        <input type="checkbox" checked={scope.include_in_search} disabled={busy}
                            onChange={e => void send(`/settings/connector-scopes/${scope.id}`, 'PATCH', { include_in_search: e.target.checked })} />
                        {' '}{t('scopes.include_in_search')}
                    </label>
                </div>
                <div className="scope-actions">
                    <button className="btn btn-secondary" disabled={busy} onClick={() => void send(`/settings/connector-scopes/${scope.id}/reindex`, 'POST')}>
                        <RefreshCw size={14} /> {t('scopes.reindex')}
                    </button>
                    <button className="btn btn-secondary" disabled={busy}
                        onClick={() => { if (confirm(t('scopes.withdraw_confirm'))) void send(`/settings/connector-scopes/${scope.id}`, 'DELETE'); }}>
                        <Trash2 size={14} /> {t('scopes.withdraw')}
                    </button>
                </div>
            </div>)}
            {!scopes.length && <div className="setting-help">{t('scopes.none_yet')}</div>}
        </div>

        {!draft && <button className="btn btn-primary" style={{ marginTop: 12 }}
            onClick={() => setDraft({ integration_connection_id: '', remote_id: '', name: '' })}>
            <Plus size={14} /> {t('scopes.add')}
        </button>}

        {draft && <div className="scope-form">
            <div className="settings-grid">
                <div className="form-group">
                    <label className="form-label">{t('scopes.connection')}</label>
                    <select className="form-select" value={draft.integration_connection_id}
                        onChange={e => setDraft({ ...draft, integration_connection_id: e.target.value })}>
                        <option value="">—</option>
                        {connections.map(c => <option key={c.id} value={c.id}>{c.name} · {c.type}</option>)}
                    </select>
                </div>
                <div className="form-group">
                    <label className="form-label">{t('scopes.remote_id')}</label>
                    <input className="form-input" value={draft.remote_id} onChange={e => setDraft({ ...draft, remote_id: e.target.value })} />
                    <div className="setting-help">{t('scopes.remote_help')}</div>
                </div>
                <div className="form-group">
                    <label className="form-label">{t('scopes.field_name')}</label>
                    <input className="form-input" value={draft.name} onChange={e => setDraft({ ...draft, name: e.target.value })} />
                </div>
            </div>
            <div className="settings-actions" style={{ marginTop: 12 }}>
                <button className="btn btn-primary" disabled={busy || !draft.integration_connection_id || !draft.remote_id}
                    onClick={async () => {
                        const ok = await send('/settings/connector-scopes', 'POST', {
                            integration_connection_id: Number(draft.integration_connection_id),
                            remote_id: draft.remote_id, name: draft.name || null, include_in_search: true,
                        });
                        if (ok) setDraft(null);
                    }}>{t('scopes.add')}</button>
                <button className="btn btn-secondary" disabled={busy} onClick={() => setDraft(null)}>{t('common.cancel')}</button>
            </div>
        </div>}
    </div>;
}
