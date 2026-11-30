import { useMemo, useState } from 'react';
import { Plus, Search, Trash2, Type, X } from 'lucide-react';
import { useT } from '../../i18n';

interface Props {
    title:string;
    guide:string;
    /** Each group is a bag of words that mean the same thing. */
    value:string[][];
    onChange:(groups:string[][])=>void;
    /** An example in the house vocabulary, shown on the empty row. */
    example:string;
}

/** What the server validates, repeated here so nothing is typed that cannot be saved. */
const MAX_GROUPS = 50;
const MAX_WORDS = 10;
const MAX_LENGTH = 120;

/**
 * The synonym and alias lists, as something a person can actually read.
 *
 * They were a 150px textarea holding one group per line, words separated by a
 * pipe. That is fine for the three groups somebody typed by hand; it is not
 * fine for the fifty-six the portal now ships with. You cannot find a group,
 * you cannot see where one ends, and a stray keystroke silently drops a word
 * when the text is parsed back.
 *
 * So each group is a row, each word is a chip that can be removed on its own,
 * and there is a search box - because the first thing anyone does with a list
 * this long is look for one entry in it. The text view is still here behind a
 * toggle, for pasting a block in or taking one out; nothing that used to be
 * possible stopped being possible.
 */
export default function SearchVocabularyEditor({ title, guide, value, onChange, example }: Props) {
    const t = useT();
    const groups = value || [];
    const [filter, setFilter] = useState('');
    const [asText, setAsText] = useState(false);
    const [draft, setDraft] = useState<Record<number, string>>({});

    const needle = filter.trim().toLowerCase();
    const shown = useMemo(
        () => groups
            .map((group, index) => ({ group, index }))
            .filter(({ group }) => !needle || group.some(w => w.toLowerCase().includes(needle))),
        [groups, needle],
    );

    const words = groups.reduce((n, g) => n + g.length, 0);
    const tooMany = groups.length > MAX_GROUPS;

    const replace = (index:number, group:string[]) =>
        onChange(groups.map((g, i) => (i === index ? group : g)));

    const addWord = (index:number) => {
        const word = (draft[index] || '').trim().slice(0, MAX_LENGTH);
        if (!word) return;
        const group = groups[index];
        if (group.some(w => w.toLowerCase() === word.toLowerCase())) {
            setDraft(d => ({ ...d, [index]: '' }));
            return;
        }
        replace(index, [...group, word].slice(0, MAX_WORDS));
        setDraft(d => ({ ...d, [index]: '' }));
    };

    // ---------------------------------------------------------- text view

    if (asText) {
        return <div className="settings-card">
            <div className="setting-row">
                <div><h2 className="settings-card-title" style={{ margin: 0 }}>{title}</h2></div>
                <button className="btn btn-secondary" onClick={() => setAsText(false)}>
                    <Type size={14}/> {t('settings.vocab_as_list')}
                </button>
            </div>
            <div className="setting-help" style={{ marginTop: 6 }}>{guide}</div>
            <textarea
                className="form-input"
                style={{ minHeight: 260, marginTop: 10, fontFamily: 'ui-monospace,Consolas,monospace', fontSize: 12 }}
                value={groups.map(g => g.join(' | ')).join('\n')}
                onChange={e => onChange(
                    e.target.value.split('\n')
                        .map(line => line.split('|').map(w => w.trim().slice(0, MAX_LENGTH)).filter(Boolean))
                        .filter(g => g.length >= 2),
                )}
            />
        </div>;
    }

    // ---------------------------------------------------------- list view

    return <div className="settings-card">
        <div className="setting-row">
            <div>
                <h2 className="settings-card-title" style={{ margin: 0 }}>{title}</h2>
                <div className="setting-help">{t('settings.vocab_count', { groups: groups.length, words })}</div>
            </div>
            <div style={{ display: 'flex', gap: 7, flexWrap: 'wrap' }}>
                <button className="btn btn-secondary" onClick={() => setAsText(true)}>
                    <Type size={14}/> {t('settings.vocab_as_text')}
                </button>
                <button
                    className="btn btn-primary"
                    disabled={tooMany}
                    onClick={() => { setFilter(''); onChange([...groups, []]); }}
                >
                    <Plus size={14}/> {t('settings.vocab_add_group')}
                </button>
            </div>
        </div>

        <div className="setting-help" style={{ marginTop: 6 }}>{guide}</div>
        {tooMany && <div className="admin-guide" style={{ marginTop: 8 }}>
            {t('settings.vocab_too_many', { max: MAX_GROUPS })}
        </div>}

        <div className="form-group" style={{ marginTop: 10, position: 'relative' }}>
            <Search size={14} style={{ position: 'absolute', left: 11, top: 12, opacity: .55 }}/>
            <input
                className="form-input"
                style={{ paddingLeft: 32 }}
                placeholder={t('settings.vocab_search')}
                value={filter}
                onChange={e => setFilter(e.target.value)}
            />
        </div>

        <div style={{ display: 'grid', gap: 8, maxHeight: 460, overflowY: 'auto', paddingRight: 2 }}>
            {!shown.length && <div className="setting-help">{t('settings.vocab_none')}</div>}

            {shown.map(({ group, index }) => (
                <div key={index} className="setting-row" style={{ alignItems: 'flex-start', gap: 10 }}>
                    <div style={{ flex: '1 1 auto', minWidth: 0 }}>
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
                            {group.map((word, at) => (
                                <span key={at} className="vocab-chip">
                                    {word}
                                    <button
                                        className="vocab-chip-x"
                                        title={t('settings.vocab_remove_word')}
                                        onClick={() => replace(index, group.filter((_, i) => i !== at))}
                                    ><X size={11}/></button>
                                </span>
                            ))}
                            {group.length < MAX_WORDS && (
                                <input
                                    className="form-input vocab-add"
                                    placeholder={group.length ? t('settings.vocab_add_word') : example}
                                    value={draft[index] || ''}
                                    maxLength={MAX_LENGTH}
                                    onChange={e => setDraft(d => ({ ...d, [index]: e.target.value }))}
                                    onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); addWord(index); } }}
                                    onBlur={() => addWord(index)}
                                />
                            )}
                        </div>
                        {group.length === 1 && (
                            <div className="setting-help" style={{ marginTop: 5 }}>{t('settings.vocab_needs_two')}</div>
                        )}
                    </div>
                    <button
                        className="icon-btn danger"
                        title={t('settings.vocab_remove_group')}
                        onClick={() => onChange(groups.filter((_, i) => i !== index))}
                    ><Trash2 size={15}/></button>
                </div>
            ))}
        </div>
    </div>;
}
