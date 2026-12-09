import { useCallback, useEffect, useState } from 'react';
import { Building2, Plus, Trash2, Save, UserPlus } from 'lucide-react';
import { useT } from '../../i18n';

/**
 * Workspaces (F25).
 *
 * A workspace is a set of departments with its own rules. The settings box
 * shows every question a workspace is allowed to answer differently; leaving
 * one blank means "follow the portal", which is said in words next to the
 * field rather than left to be inferred from an empty input.
 */

type Member = { user_id: number; name: string | null; email: string | null; membership: string };

export type Workspace = {
    id: number; name: string; slug: string; description: string | null;
    is_active: boolean; is_default: boolean; owner: string | null; owner_user_id: number | null;
    settings: Record<string, unknown>; department_ids: number[]; members: Member[];
};

type Department = { id: number; name: string; workspace_id: number | null };

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

const TEXT_KEYS = ['vocabulary', 'default_policy'] as const;

export default function WorkspacesPanel() {
    const t = useT();
    const [workspaces, setWorkspaces] = useState<Workspace[]>([]);
    const [departments, setDepartments] = useState<Department[]>([]);
    const [memberships, setMemberships] = useState<string[]>([]);
    const [draft, setDraft] = useState<Partial<Workspace> | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');

    const load = useCallback(async () => {
        const r = await fetch('/settings/workspaces', { headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const data = await r.json();
        setWorkspaces(data.workspaces || []);
        setDepartments(data.departments || []);
        setMemberships(data.memberships || []);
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
            setMessage(data.message || (r.ok ? '' : t('common.error')));
            if (r.ok) await load();
            return r.ok;
        } finally { setBusy(false); }
    };

    const save = async () => {
        if (!draft) return;
        const body = {
            name: draft.name, description: draft.description, is_active: draft.is_active !== false,
            owner_user_id: draft.owner_user_id ?? null, settings: draft.settings ?? {},
        };
        const ok = draft.id
            ? await send(`/settings/workspaces/${draft.id}`, 'PATCH', body)
            : await send('/settings/workspaces', 'POST', body);
        if (ok) setDraft(null);
    };

    const setSetting = (key: string, value: unknown) =>
        setDraft(d => d && ({ ...d, settings: { ...(d.settings || {}), [key]: value } }));

    const settingValue = (key: string) => {
        const value = draft?.settings?.[key];
        if (value === undefined || value === null) return '';
        return Array.isArray(value) ? value.join(', ') : String(value);
    };

    const listField = (key: string, label: string) => <div className="form-group" key={key}>
        <label className="form-label">{label}</label>
        <input className="form-input" value={settingValue(key)}
            onChange={e => {
                const parts = e.target.value.split(',').map(x => x.trim()).filter(Boolean);
                setSetting(key, parts.length ? parts : null);
            }} />
        <div className="setting-help">{settingValue(key) ? '' : t('workspaces.inherits')}</div>
    </div>;

    return <div className="settings-section" id="workspaces">
        <div className="setting-title"><Building2 size={16} /> {t('workspaces.title')}</div>
        <div className="setting-help">{t('workspaces.guide')}</div>
        {message && <div className="admin-guide" style={{ marginTop: 8 }}>{message}</div>}

        <div className="workspace-list" style={{ marginTop: 12 }}>
            {workspaces.map(w => <div key={w.id} className="workspace-row">
                <div>
                    <div className="setting-title">
                        {w.name}{w.is_default ? ' · ' + t('workspaces.is_default') : ''}{w.is_active ? '' : ' · ' + t('common.inactive')}
                    </div>
                    <div className="setting-help">{w.description || ''}</div>
                    <div className="setting-help">
                        {t('workspaces.departments')}: {w.department_ids.map(id => departments.find(d => d.id === id)?.name).filter(Boolean).join(', ') || '—'}
                    </div>
                    <div className="setting-help">
                        {t('workspaces.members')}: {w.members.length
                            ? w.members.map(m => `${m.name} (${t('workspaces.membership_' + m.membership)})`).join(', ')
                            : '—'}
                    </div>
                    {Object.keys(w.settings).length > 0 && <div className="setting-help">
                        {t('workspaces.settings_title')}: {Object.keys(w.settings).join(', ')}
                    </div>}
                </div>
                <div className="workspace-actions">
                    <button className="btn btn-secondary" disabled={busy} onClick={() => setDraft({ ...w })}>{t('common.edit')}</button>
                    {!w.is_default && <button className="btn btn-secondary" disabled={busy}
                        onClick={() => { if (confirm(t('workspaces.remove'))) void send(`/settings/workspaces/${w.id}`, 'DELETE'); }}>
                        <Trash2 size={14} />
                    </button>}
                </div>
            </div>)}
            {!workspaces.length && <div className="setting-help">{t('workspaces.none_yet')}</div>}
        </div>

        {!draft && <button className="btn btn-primary" style={{ marginTop: 12 }} onClick={() => setDraft({ name: '', description: '', is_active: true, settings: {} })}>
            <Plus size={14} /> {t('workspaces.add')}
        </button>}

        {draft && <div className="workspace-form">
            <div className="settings-grid">
                <div className="form-group"><label className="form-label">{t('workspaces.field_name')}</label>
                    <input className="form-input" value={draft.name || ''} onChange={e => setDraft({ ...draft, name: e.target.value })} /></div>
                <div className="form-group"><label className="form-label">{t('workspaces.field_description')}</label>
                    <input className="form-input" value={draft.description || ''} onChange={e => setDraft({ ...draft, description: e.target.value })} /></div>
                <div className="form-group"><label className="form-label">{t('workspaces.field_active')}</label>
                    <input type="checkbox" checked={draft.is_active !== false} onChange={e => setDraft({ ...draft, is_active: e.target.checked })} /></div>
            </div>

            <div className="setting-title" style={{ marginTop: 10 }}>{t('workspaces.settings_title')}</div>
            <div className="settings-grid">
                {listField('required_fields', t('workspaces.setting_required_fields'))}
                {listField('connector_ids', t('workspaces.setting_connector_ids'))}
                <div className="form-group"><label className="form-label">{t('workspaces.setting_retention_days')}</label>
                    <input className="form-input" type="number" min={0} value={settingValue('retention_days')}
                        onChange={e => setSetting('retention_days', e.target.value === '' ? null : Number(e.target.value))} />
                    <div className="setting-help">{settingValue('retention_days') ? '' : t('workspaces.inherits')}</div></div>
                <div className="form-group"><label className="form-label">{t('workspaces.setting_ai_provider_id')}</label>
                    <input className="form-input" type="number" min={1} value={settingValue('ai_provider_id')}
                        onChange={e => setSetting('ai_provider_id', e.target.value === '' ? null : Number(e.target.value))} />
                    <div className="setting-help">{settingValue('ai_provider_id') ? '' : t('workspaces.inherits')}</div></div>
                {TEXT_KEYS.map(key => <div className="form-group" key={key}>
                    <label className="form-label">{t('workspaces.setting_' + key)}</label>
                    <input className="form-input" value={settingValue(key)}
                        onChange={e => setSetting(key, e.target.value || null)} />
                    <div className="setting-help">{settingValue(key) ? '' : t('workspaces.inherits')}</div>
                </div>)}
            </div>

            {draft.id && <>
                <div className="setting-title" style={{ marginTop: 10 }}>{t('workspaces.departments')}</div>
                <div className="settings-grid">
                    <div className="form-group">
                        <label className="form-label">{t('workspaces.assign_department')}</label>
                        <select className="form-select" defaultValue=""
                            onChange={e => { if (e.target.value) void send(`/settings/workspaces/${draft.id}/departments`, 'POST', { department_id: Number(e.target.value) }); }}>
                            <option value="">—</option>
                            {departments.map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
                        </select>
                    </div>
                </div>

                <div className="setting-title" style={{ marginTop: 10 }}>{t('workspaces.members')}</div>
                <div className="setting-help">{t('workspaces.external_note')}</div>
                <MemberAdder memberships={memberships} busy={busy}
                    onAdd={(userId, membership) => void send(`/settings/workspaces/${draft.id}/members`, 'POST', { user_id: userId, membership })} />
                {(workspaces.find(w => w.id === draft.id)?.members || []).map(m => <div key={m.user_id} className="setting-help">
                    {m.name} · {t('workspaces.membership_' + m.membership)}
                    <button className="btn btn-secondary" style={{ marginInlineStart: 8 }} disabled={busy}
                        onClick={() => void send(`/settings/workspaces/${draft.id}/members/${m.user_id}`, 'DELETE')}>{t('workspaces.remove')}</button>
                </div>)}
            </>}

            <div className="settings-actions" style={{ marginTop: 12 }}>
                <button className="btn btn-primary" disabled={busy} onClick={() => void save()}><Save size={14} /> {t('common.save')}</button>
                <button className="btn btn-secondary" disabled={busy} onClick={() => setDraft(null)}>{t('common.cancel')}</button>
            </div>
        </div>}
    </div>;
}

/** Find a person, choose their capacity, add them. */
function MemberAdder({ memberships, busy, onAdd }: { memberships: string[]; busy: boolean; onAdd: (userId: number, membership: string) => void }) {
    const t = useT();
    const [search, setSearch] = useState('');
    const [people, setPeople] = useState<{ id: number; name: string; email: string }[]>([]);
    const [chosen, setChosen] = useState<number | null>(null);
    const [membership, setMembership] = useState('member');

    useEffect(() => {
        const handle = setTimeout(async () => {
            const r = await fetch('/shares/recipients?q=' + encodeURIComponent(search), { headers: { Accept: 'application/json' } });
            if (r.ok) setPeople((await r.json()).users || []);
        }, 250);
        return () => clearTimeout(handle);
    }, [search]);

    return <div className="settings-grid">
        <div className="form-group">
            <label className="form-label">{t('sharing.search_people')}</label>
            <input className="form-input" value={search} onChange={e => setSearch(e.target.value)} />
            <select className="form-select" value={chosen ?? ''} onChange={e => setChosen(e.target.value ? Number(e.target.value) : null)}>
                <option value="">—</option>
                {people.map(p => <option key={p.id} value={p.id}>{p.name} · {p.email}</option>)}
            </select>
        </div>
        <div className="form-group">
            <label className="form-label">{t('workspaces.add_member')}</label>
            <select className="form-select" value={membership} onChange={e => setMembership(e.target.value)}>
                {memberships.map(m => <option key={m} value={m}>{t('workspaces.membership_' + m)}</option>)}
            </select>
            <button className="btn btn-secondary" disabled={!chosen || busy} onClick={() => chosen && onAdd(chosen, membership)}>
                <UserPlus size={14} /> {t('workspaces.add_member')}
            </button>
        </div>
    </div>;
}
