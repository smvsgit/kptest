import { useCallback, useEffect, useState } from 'react';
import { Bot, Plus, Trash2, LogIn, LogOut, PlugZap, CheckCircle2, AlertTriangle, KeyRound } from 'lucide-react';
import { useT } from '../../i18n';

/**
 * The AI services the organisation has chosen to use.
 *
 * Nothing is built in and no provider is preferred. An administrator adds a
 * provider, authorises it either with a key or by signing in through the
 * provider's own page, tests it, and then points AI tagging or AI search at
 * it. A credential never comes back out of the server, so the fields here say
 * whether one is set, never what it is.
 */

type Credentials = {
    has_api_key: boolean; has_client_secret: boolean; signed_in: boolean;
    can_refresh: boolean; account: string | null; expires_at: string | null; expired: boolean;
    // Which credential a call would use right now, when a provider holds both.
    active_auth: 'api_key' | 'oauth2' | 'none';
};

export type AiProvider = {
    id: number; name: string; protocol: string; base_url: string; model: string | null;
    auth_type: 'api_key' | 'oauth2' | 'both' | 'none';
    oauth_authorize_url: string | null; oauth_token_url: string | null;
    oauth_client_id: string | null; oauth_scopes: string | null;
    is_active: boolean; timeout_seconds: number; usable: boolean;
    last_ok_at: string | null; last_error: string | null; credentials: Credentials;
};

type Draft = Partial<AiProvider> & { api_key?: string; client_secret?: string };

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

const BLANK: Draft = {
    name: '', protocol: 'openai-chat', base_url: '', model: '',
    auth_type: 'api_key', is_active: true, timeout_seconds: 20,
    oauth_authorize_url: '', oauth_token_url: '', oauth_client_id: '', oauth_scopes: '',
};

export default function AiProvidersPanel() {
    const t = useT();
    const [providers, setProviders] = useState<AiProvider[]>([]);
    const [callbackUrl, setCallbackUrl] = useState('');
    const [draft, setDraft] = useState<Draft | null>(null);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');

    const load = useCallback(async () => {
        const r = await fetch('/settings/ai/providers', { headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const data = await r.json();
        setProviders(data.providers || []);
        setCallbackUrl(data.callback_url || '');
    }, []);

    useEffect(() => { void load(); }, [load]);

    // The provider redirects the browser back to Settings with the outcome.
    useEffect(() => {
        const outcome = new URLSearchParams(window.location.search).get('ai_signin');
        if (outcome) setMessage(t('ai.signin_' + outcome));
    }, [t]);

    const send = async (url: string, method: string, body?: unknown) => {
        setBusy(true); setMessage('');
        try {
            const r = await fetch(url, {
                method,
                headers: { 'X-CSRF-TOKEN': csrf(), 'Content-Type': 'application/json', Accept: 'application/json' },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            const data = await r.json().catch(() => ({}));
            if (!r.ok) throw new Error(data.message || Object.values(data.errors || {}).flat().join('; ') || t('ai.failed'));
            await load();
            return data;
        } catch (e) {
            setMessage(e instanceof Error ? e.message : t('ai.failed'));
            return null;
        } finally { setBusy(false); }
    };

    const save = async () => {
        if (!draft) return;
        const data = draft.id
            ? await send(`/settings/ai/providers/${draft.id}`, 'PATCH', draft)
            : await send('/settings/ai/providers', 'POST', draft);
        if (data) { setMessage(data.message || ''); setDraft(null); }
    };

    const signIn = async (provider: AiProvider) => {
        const data = await send(`/settings/ai/providers/${provider.id}/connect`, 'POST');
        // Leaving for the provider's own page is the whole point: the portal
        // never sees the password, only the code that comes back.
        if (data?.redirect) window.location.href = data.redirect;
    };

    const test = async (provider: AiProvider) => {
        const data = await send(`/settings/ai/providers/${provider.id}/test`, 'POST');
        if (data) setMessage(data.message + (data.reply ? ` — "${data.reply}"` : ''));
    };

    const field = (key: keyof Draft, label: string, type = 'text', placeholder = '') =>
        <div className="form-group">
            <label className="form-label">{label}</label>
            <input className="form-input" type={type} placeholder={placeholder}
                value={(draft?.[key] as string) ?? ''}
                onChange={e => setDraft({ ...draft, [key]: e.target.value })} />
        </div>;

    return <div className="settings-card">
        <h2 className="settings-card-title"><Bot size={18} /> {t('ai.providers_title')}</h2>
        <div className="setting-help">{t('ai.providers_guide')}</div>

        {message && <div className="settings-inline-message">{message}</div>}

        <div className="ai-provider-list">
            {providers.map(p => <div key={p.id} className="ai-provider-row">
                <div className="ai-provider-head">
                    <div>
                        <div className="setting-title">
                            {p.usable ? <CheckCircle2 size={14} className="ai-ok" /> : <AlertTriangle size={14} className="ai-warn" />} {p.name}
                        </div>
                        <div className="setting-help">{p.protocol} · {p.model || t('ai.no_model')} · {p.base_url}</div>
                        {(p.auth_type === 'oauth2' || p.auth_type === 'both') && <div className="setting-help">
                            {p.credentials.signed_in
                                ? t('ai.signed_in_as', { account: p.credentials.account || t('ai.account_unknown') })
                                : t('ai.not_signed_in')}
                            {p.credentials.expired ? ' · ' + t('ai.token_expired') : ''}
                        </div>}
                        {(p.auth_type === 'api_key' || p.auth_type === 'both') && <div className="setting-help">
                            <KeyRound size={11} /> {p.credentials.has_api_key ? t('ai.key_set') : t('ai.key_missing')}
                        </div>}
                        {p.auth_type === 'both' && <div className="setting-help">
                            {t('ai.using_now', { which: t(p.credentials.active_auth === 'oauth2' ? 'ai.auth_oauth' : p.credentials.active_auth === 'api_key' ? 'ai.auth_key' : 'ai.key_missing') })}
                        </div>}
                        {p.last_error && <div className="setting-help ai-warn">{p.last_error}</div>}
                    </div>
                    <div className="ai-provider-actions">
                        <button className="btn btn-secondary" disabled={busy} onClick={() => test(p)}><PlugZap size={14} /> {t('ai.test')}</button>
                        {(p.auth_type === 'oauth2' || p.auth_type === 'both') && (p.credentials.signed_in
                            ? <button className="btn btn-secondary" disabled={busy} onClick={() => send(`/settings/ai/providers/${p.id}/connect`, 'DELETE')}><LogOut size={14} /> {t('ai.sign_out')}</button>
                            : <button className="btn btn-primary" disabled={busy} onClick={() => signIn(p)}><LogIn size={14} /> {t('ai.sign_in')}</button>)}
                        <button className="btn btn-secondary" disabled={busy} onClick={() => setDraft({ ...p })}>{t('common.edit')}</button>
                        <button className="btn btn-secondary" disabled={busy}
                            onClick={() => { if (confirm(t('ai.remove_confirm', { name: p.name }))) void send(`/settings/ai/providers/${p.id}`, 'DELETE'); }}>
                            <Trash2 size={14} />
                        </button>
                    </div>
                </div>
            </div>)}
            {!providers.length && <div className="setting-help">{t('ai.none_yet')}</div>}
        </div>

        {!draft && <button className="btn btn-primary" style={{ marginTop: 12 }} onClick={() => setDraft({ ...BLANK })}>
            <Plus size={14} /> {t('ai.add_provider')}
        </button>}

        {draft && <div className="ai-provider-form">
            <div className="settings-grid">
                {field('name', t('ai.field_name'), 'text', 'Anthropic Claude')}
                <div className="form-group">
                    <label className="form-label">{t('ai.field_protocol')}</label>
                    <select className="form-select" value={draft.protocol}
                        onChange={e => setDraft({ ...draft, protocol: e.target.value })}>
                        <option value="openai-chat">{t('ai.protocol_openai')}</option>
                        <option value="anthropic-messages">{t('ai.protocol_anthropic')}</option>
                    </select>
                    <div className="setting-help">{t('ai.protocol_help')}</div>
                </div>
                {field('base_url', t('ai.field_base_url'), 'url', 'https://api.anthropic.com/v1')}
                {field('model', t('ai.field_model'), 'text', 'claude-sonnet-4-5')}
                <div className="form-group">
                    <label className="form-label">{t('ai.field_auth')}</label>
                    <select className="form-select" value={draft.auth_type}
                        onChange={e => setDraft({ ...draft, auth_type: e.target.value as Draft['auth_type'] })}>
                        <option value="api_key">{t('ai.auth_key')}</option>
                        <option value="oauth2">{t('ai.auth_oauth')}</option>
                        <option value="both">{t('ai.auth_both')}</option>
                        <option value="none">{t('ai.auth_none')}</option>
                    </select>
                </div>
                <div className="form-group">
                    <label className="form-label">{t('ai.field_timeout')}</label>
                    <input className="form-input" type="number" min={5} max={120} value={draft.timeout_seconds ?? 20}
                        onChange={e => setDraft({ ...draft, timeout_seconds: Number(e.target.value) })} />
                </div>
            </div>

            {(draft.auth_type === 'api_key' || draft.auth_type === 'both') && <div className="form-group">
                <label className="form-label">{t('ai.field_api_key')}</label>
                <input className="form-input" type="password" autoComplete="new-password"
                    placeholder={draft.credentials?.has_api_key ? t('ai.key_kept') : ''}
                    value={draft.api_key ?? ''} onChange={e => setDraft({ ...draft, api_key: e.target.value })} />
                <div className="setting-help">{t('ai.key_help')}</div>
            </div>}

            {(draft.auth_type === 'oauth2' || draft.auth_type === 'both') && <div className="ai-oauth-block">
                <div className="setting-help">{t('ai.oauth_help')}</div>
                <div className="settings-grid">
                    {field('oauth_authorize_url', t('ai.field_authorize_url'), 'url')}
                    {field('oauth_token_url', t('ai.field_token_url'), 'url')}
                    {field('oauth_client_id', t('ai.field_client_id'))}
                    {field('oauth_scopes', t('ai.field_scopes'))}
                </div>
                <div className="form-group">
                    <label className="form-label">{t('ai.field_client_secret')}</label>
                    <input className="form-input" type="password" autoComplete="new-password"
                        placeholder={draft.credentials?.has_client_secret ? t('ai.key_kept') : ''}
                        value={draft.client_secret ?? ''} onChange={e => setDraft({ ...draft, client_secret: e.target.value })} />
                </div>
                <div className="setting-help">{t('ai.callback_help')}<code>{callbackUrl}</code></div>
            </div>}

            <div className="settings-actions">
                <button className="btn btn-primary" disabled={busy} onClick={save}>{t('common.save')}</button>
                <button className="btn btn-secondary" disabled={busy} onClick={() => setDraft(null)}>{t('common.cancel')}</button>
            </div>
        </div>}
    </div>;
}
