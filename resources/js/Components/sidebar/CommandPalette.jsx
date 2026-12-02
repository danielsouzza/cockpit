import { router } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import SpaceAvatar from './SpaceAvatar';
import { folderRows, STATUS_LABEL } from './spaces';

/**
 * ⌘K / Ctrl+K — pular pra qualquer pasta (principal ou frente) de
 * qualquer espaço, ou pras telas fixas. Setas + Enter.
 */
export default function CommandPalette({ spaces, open, onClose }) {
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const listRef = useRef(null);

    const items = useMemo(() => {
        const folders = spaces.flatMap((s) =>
            folderRows(s).map((row) => ({
                key: `p${row.folder.id}`,
                space: s.name,
                label: row.member ? row.folder.name : s.name,
                sub: row.depth === 0 && !row.member && row.folder.id === s.id ? `${row.label}${row.sub ? ` · ${row.sub}` : ''}` : (row.sub ?? row.label),
                status: row.folder.status,
                href: route('projects.show', row.folder.id),
            })),
        );
        const pages = [
            { key: 'dash', label: 'Espaços', sub: 'todos os espaços', href: route('dashboard') },
            { key: 'ws', label: 'Workspace', sub: 'vários terminais lado a lado', href: route('workspace') },
            { key: 'new', label: 'Novo espaço', sub: 'template ou clone do GitHub', href: route('projects.new') },
            { key: 'int', label: 'Integrações', sub: 'GitHub, quadros de tarefa', href: route('integrations.index') },
        ];
        const q = query.trim().toLowerCase();
        const all = [...folders, ...pages];
        return q ? all.filter((it) => `${it.label} ${it.sub}`.toLowerCase().includes(q)) : all;
    }, [spaces, query]);

    useEffect(() => {
        if (open) {
            setQuery('');
            setIndex(0);
        }
    }, [open]);
    useEffect(() => setIndex(0), [query]);
    useEffect(() => {
        listRef.current?.querySelector('[data-selected]')?.scrollIntoView({ block: 'nearest' });
    }, [index]);

    if (!open) return null;

    const go = (it) => {
        onClose();
        router.visit(it.href);
    };

    const onKeyDown = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setIndex((i) => Math.min(i + 1, items.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setIndex((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter' && items[index]) {
            e.preventDefault();
            go(items[index]);
        } else if (e.key === 'Escape') {
            onClose();
        }
    };

    return (
        <div className="cmdk-backdrop" onMouseDown={onClose}>
            <div className="cmdk" onMouseDown={(e) => e.stopPropagation()} role="dialog" aria-label="Ir para">
                <div className="cmdk-input-row">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
                    <input autoFocus className="cmdk-input" placeholder="Ir para espaço, branch ou tela…" value={query} onChange={(e) => setQuery(e.target.value)} onKeyDown={onKeyDown} />
                    <kbd className="kbd">esc</kbd>
                </div>
                <div className="cmdk-list" ref={listRef}>
                    {items.length === 0 && <p className="space-empty">Nada encontrado.</p>}
                    {items.map((it, i) => (
                        <button
                            key={it.key}
                            type="button"
                            className="cmdk-item"
                            data-selected={i === index ? '' : undefined}
                            onMouseEnter={() => setIndex(i)}
                            onClick={() => go(it)}
                        >
                            {it.space ? <SpaceAvatar name={it.space} size={18} /> : <span className="cmdk-page-icon">→</span>}
                            <span className="cmdk-label">{it.label}</span>
                            <span className="cmdk-sub">{it.sub}</span>
                            {it.status && it.status !== 'idle' && <span className="status-dot" data-status={it.status} title={STATUS_LABEL[it.status]} />}
                        </button>
                    ))}
                </div>
            </div>
        </div>
    );
}
