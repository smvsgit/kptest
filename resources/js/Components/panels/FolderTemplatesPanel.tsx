import { useCallback, useEffect, useState } from 'react';
import { FolderTree, Plus, Trash2, Eye, Save, FolderPlus } from 'lucide-react';
import { useT } from '../../i18n';

/**
 * Folder templates: the shape of a project, written once (F28).
 *
 * The editor is a small tree. Every node is a folder; a node can say what it
 * is within a project, and a node can repeat over the scenes or the stages,
 * which is how one row becomes a whole Scene group. The preview runs on the
 * server with the same code that creates the folders, so what is shown here
 * is what gets made - no second implementation to drift.
 */

type Node = { name: string; role?: string | null; repeat?: string | null; children?: Node[] };

export type Template = {
    id: number; name: string; description: string | null;
    department_id: number | null; is_active: boolean; structure: Node[]; node_count: number;
};

type Department = { id: number; name: string };

type Preview = { tree: { name: string; role: string | null; children: unknown[] }[]; count: number };

const csrf = () => (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';

const BLANK: Partial<Template> = {
    name: '', description: '', department_id: null, is_active: true,
    structure: [{ name: '{year}_{project}_{department}_{azure_id}', role: 'project', children: [] }],
};

/** Replace the node at `path` using `change`; returns a new tree. */
function editAt(nodes: Node[], path: number[], change: (node: Node) => Node | null): Node[] {
    const [head, ...rest] = path;
    return nodes.flatMap((node, index) => {
        if (index !== head) return [node];
        if (rest.length === 0) {
            const next = change(node);
            return next ? [next] : [];
        }
        return [{ ...node, children: editAt(node.children || [], rest, change) }];
    });
}

export default function FolderTemplatesPanel() {
    const t = useT();
    const [templates, setTemplates] = useState<Template[]>([]);
    const [departments, setDepartments] = useState<Department[]>([]);
    const [draft, setDraft] = useState<Partial<Template> | null>(null);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [variables, setVariables] = useState({ year: String(new Date().getFullYear()), project: '', department: '', azure_id: '', scenes: '', stages: '' });
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');

    const load = useCallback(async () => {
        const r = await fetch('/settings/folder-templates', { headers: { Accept: 'application/json' } });
        if (!r.ok) return;
        const data = await r.json();
        setTemplates(data.templates || []);
        setDepartments(data.departments || []);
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
            if (r.ok) { setDraft(null); setPreview(null); await load(); }
            return r.ok;
        } finally { setBusy(false); }
    };

    const save = () => {
        if (!draft) return;
        const body = {
            name: draft.name, description: draft.description, department_id: draft.department_id,
            is_active: draft.is_active, structure: draft.structure,
        };
        return draft.id
            ? send(`/settings/folder-templates/${draft.id}`, 'PATCH', body)
            : send('/settings/folder-templates', 'POST', body);
    };

    const runPreview = async (template: Template) => {
        setBusy(true);
        try {
            const r = await fetch(`/folders/templates/${template.id}/preview`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                body: JSON.stringify({ variables }),
            });
            setPreview(r.ok ? await r.json() : null);
        } finally { setBusy(false); }
    };

    const nodes = draft?.structure || [];
    const change = (path: number[], patch: Partial<Node>) =>
        setDraft(d => d && ({ ...d, structure: editAt(d.structure || [], path, n => ({ ...n, ...patch })) }));
    const remove = (path: number[]) =>
        setDraft(d => d && ({ ...d, structure: editAt(d.structure || [], path, () => null) }));
    const addChild = (path: number[]) =>
        setDraft(d => d && ({ ...d, structure: editAt(d.structure || [], path, n => ({ ...n, children: [...(n.children || []), { name: '', children: [] }] })) }));

    const renderNodes = (list: Node[], path: number[] = []): JSX.Element[] => list.map((node, index) => {
        const here = [...path, index];
        return <div key={here.join('-')} className="template-node" style={{ marginInlineStart: path.length * 18 }}>
            <div className="template-node-row">
                <input className="form-input" value={node.name} placeholder={t('templates.node_name')}
                    onChange={e => change(here, { name: e.target.value })} />
                <select className="form-select" value={node.role || ''} onChange={e => change(here, { role: e.target.value || null })}>
                    <option value="">{t('templates.role_none')}</option>
                    <option value="project">{t('templates.role_project')}</option>
                    <option value="stage">{t('templates.role_stage')}</option>
                    <option value="scene">{t('templates.role_scene')}</option>
                </select>
                <select className="form-select" value={node.repeat || ''} onChange={e => change(here, { repeat: e.target.value || null })}>
                    <option value="">{t('templates.repeat_none')}</option>
                    <option value="scenes">{t('templates.repeat_scenes')}</option>
                    <option value="stages">{t('templates.repeat_stages')}</option>
                </select>
                <button className="btn btn-secondary" title={t('templates.add_child')} onClick={() => addChild(here)}><FolderPlus size={14} /></button>
                <button className="btn btn-secondary" title={t('templates.remove_node')} onClick={() => remove(here)}><Trash2 size={14} /></button>
            </div>
            {renderNodes(node.children || [], here)}
        </div>;
    });

    const previewTree = (tree: Preview['tree'], depth = 0): JSX.Element[] => tree.flatMap((node, index) => [
        <div key={`${depth}-${index}-${node.name}`} className="setting-help" style={{ marginInlineStart: depth * 16 }}>
            <FolderTree size={11} /> {node.name}{node.role ? ' · ' + t('templates.role_' + node.role) : ''}
        </div>,
        ...previewTree((node.children || []) as Preview['tree'], depth + 1),
    ]);

    return <div className="settings-section" id="folder-templates">
        <div className="setting-title"><FolderTree size={16} /> {t('templates.title')}</div>
        <div className="setting-help">{t('templates.guide')}</div>
        {message && <div className="admin-guide" style={{ marginTop: 8 }}>{message}</div>}

        <div className="template-list" style={{ marginTop: 12 }}>
            {templates.map(tpl => <div key={tpl.id} className="template-row">
                <div>
                    <div className="setting-title">{tpl.name}{tpl.is_active ? '' : ' · ' + t('common.inactive')}</div>
                    <div className="setting-help">
                        {tpl.description || ''} {t('templates.node_count', { count: String(tpl.node_count) })}
                        {' · '}{tpl.department_id ? (departments.find(d => d.id === tpl.department_id)?.name || '') : t('templates.all_departments')}
                    </div>
                </div>
                <div className="template-actions">
                    <button className="btn btn-secondary" disabled={busy} onClick={() => void runPreview(tpl)}><Eye size={14} /> {t('templates.preview')}</button>
                    <button className="btn btn-secondary" disabled={busy} onClick={() => { setDraft({ ...tpl }); setPreview(null); }}>{t('common.edit')}</button>
                    <button className="btn btn-secondary" disabled={busy}
                        onClick={() => { if (confirm(t('templates.remove_node'))) void send(`/settings/folder-templates/${tpl.id}`, 'DELETE'); }}>
                        <Trash2 size={14} />
                    </button>
                </div>
            </div>)}
            {!templates.length && <div className="setting-help">{t('templates.none_yet')}</div>}
        </div>

        {preview && <div className="template-preview">
            <div className="setting-title">{t('templates.preview_title')} · {t('templates.preview_count', { count: String(preview.count) })}</div>
            {previewTree(preview.tree)}
        </div>}

        <div className="settings-grid" style={{ marginTop: 12 }}>
            <div className="form-group"><label className="form-label">{t('templates.var_year')}</label>
                <input className="form-input" value={variables.year} onChange={e => setVariables({ ...variables, year: e.target.value })} /></div>
            <div className="form-group"><label className="form-label">{t('templates.var_project')}</label>
                <input className="form-input" value={variables.project} onChange={e => setVariables({ ...variables, project: e.target.value })} /></div>
            <div className="form-group"><label className="form-label">{t('templates.var_department')}</label>
                <input className="form-input" value={variables.department} onChange={e => setVariables({ ...variables, department: e.target.value })} /></div>
            <div className="form-group"><label className="form-label">{t('templates.var_azure')}</label>
                <input className="form-input" value={variables.azure_id} onChange={e => setVariables({ ...variables, azure_id: e.target.value })} /></div>
            <div className="form-group"><label className="form-label">{t('templates.var_scenes')}</label>
                <textarea className="form-input" rows={3} value={variables.scenes} onChange={e => setVariables({ ...variables, scenes: e.target.value })} /></div>
            <div className="form-group"><label className="form-label">{t('templates.var_stages')}</label>
                <textarea className="form-input" rows={3} value={variables.stages} onChange={e => setVariables({ ...variables, stages: e.target.value })} /></div>
        </div>

        {!draft && <button className="btn btn-primary" style={{ marginTop: 12 }} onClick={() => setDraft({ ...BLANK })}>
            <Plus size={14} /> {t('templates.add')}
        </button>}

        {draft && <div className="template-form">
            <div className="settings-grid">
                <div className="form-group"><label className="form-label">{t('templates.field_name')}</label>
                    <input className="form-input" value={draft.name || ''} onChange={e => setDraft({ ...draft, name: e.target.value })} /></div>
                <div className="form-group"><label className="form-label">{t('templates.field_description')}</label>
                    <input className="form-input" value={draft.description || ''} onChange={e => setDraft({ ...draft, description: e.target.value })} /></div>
                <div className="form-group"><label className="form-label">{t('templates.field_department')}</label>
                    <select className="form-select" value={draft.department_id ?? ''}
                        onChange={e => setDraft({ ...draft, department_id: e.target.value ? Number(e.target.value) : null })}>
                        <option value="">{t('templates.all_departments')}</option>
                        {departments.map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
                    </select></div>
                <div className="form-group"><label className="form-label">{t('templates.field_active')}</label>
                    <input type="checkbox" checked={draft.is_active !== false}
                        onChange={e => setDraft({ ...draft, is_active: e.target.checked })} /></div>
            </div>

            <div className="setting-title" style={{ marginTop: 10 }}>{t('templates.structure')}</div>
            <div className="setting-help">{t('templates.variables_help')}</div>
            {renderNodes(nodes)}
            <button className="btn btn-secondary" style={{ marginTop: 8 }}
                onClick={() => setDraft({ ...draft, structure: [...nodes, { name: '', children: [] }] })}>
                <Plus size={14} /> {t('templates.add_root')}
            </button>

            <div className="settings-actions" style={{ marginTop: 12 }}>
                <button className="btn btn-primary" disabled={busy} onClick={() => void save()}><Save size={14} /> {t('common.save')}</button>
                <button className="btn btn-secondary" disabled={busy} onClick={() => { setDraft(null); setPreview(null); }}>{t('common.cancel')}</button>
            </div>
        </div>}
    </div>;
}
