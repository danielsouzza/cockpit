import { router } from '@inertiajs/react';
import { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import SpaceAvatar from './SpaceAvatar';
import { folderRows, isActiveFolder, STATUS_LABEL } from './spaces';

export function isProjectSwitcherShortcut(event) {
    return event.ctrlKey && event.shiftKey && !event.altKey && !event.metaKey && event.code === 'KeyZ' && !event.isComposing;
}

/**
 * ⌘K / Ctrl+K — pular pra qualquer pasta (principal ou frente) de
 * qualquer espaço, ou pras telas fixas. Setas + Enter.
 */
export default function CommandPalette({ spaces, open, activeOnly = false, commitOnRelease = false, currentId, onClose }) {
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const listRef = useRef(null);
    const moved = useRef(false);
    const listId = useId();

    const items = useMemo(() => {
        const folders = spaces.flatMap((s) =>
            folderRows(s).filter((row) => !activeOnly || row.folder.id === currentId || isActiveFolder(row.folder)).map((row) => ({
                key: `p${row.folder.id}`,
                space: s.name,
                label: row.member ? row.folder.name : s.name,
                sub: row.depth === 0 && !row.member && row.folder.id === s.id ? `${row.label}${row.sub ? ` · ${row.sub}` : ''}` : (row.sub ?? row.label),
                status: row.folder.status,
                current: row.folder.id === currentId,
                online: row.folder.online,
                updatedAt: row.folder.updated_at ?? '',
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
        const all = activeOnly ? folders.sort((a, b) => Number(b.current) - Number(a.current) || b.updatedAt.localeCompare(a.updatedAt)) : [...folders, ...pages];
        return q ? all.filter((it) => `${it.label} ${it.sub}`.toLowerCase().includes(q)) : all;
    }, [spaces, query, activeOnly, currentId]);

    const selectedIndex = Math.min(index, Math.max(0, items.length - 1));

    useEffect(() => {
        if (open) {
            setQuery('');
            setIndex(0);
        }
    }, [open]);
    useEffect(() => setIndex(0), [query]);
    useEffect(() => {
        listRef.current?.querySelector('[data-selected]')?.scrollIntoView({ block: 'nearest' });
    }, [selectedIndex, items]);

    const go = useCallback((it) => {
        onClose();
        if (it && !(activeOnly && it.current)) router.visit(it.href);
    }, [activeOnly, onClose]);

    const selected = items[selectedIndex];

    useLayoutEffect(() => {
        if (!open || !commitOnRelease) return undefined;

        const onRelease = (e) => {
            if (e.key !== 'Control' && e.key !== 'Shift') return;
            window.removeEventListener('keyup', onRelease, true);
            go(moved.current ? selected : null);
        };
        window.addEventListener('keyup', onRelease, true);
        window.addEventListener('blur', onClose);
        return () => {
            window.removeEventListener('keyup', onRelease, true);
            window.removeEventListener('blur', onClose);
        };
    }, [open, commitOnRelease, selected, go, onClose]);

    if (!open) return null;

    const onKeyDown = (e) => {
        if (activeOnly && isProjectSwitcherShortcut(e)) {
            e.preventDefault();
            if (!e.repeat && items.length) {
                moved.current = true;
                setIndex((selectedIndex + 1) % items.length);
            }
        } else if (e.key === 'ArrowDown') {
            e.preventDefault();
            moved.current = true;
            setIndex(Math.min(selectedIndex + 1, Math.max(0, items.length - 1)));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            moved.current = true;
            setIndex(Math.max(selectedIndex - 1, 0));
        } else if (e.key === 'Enter' && items[selectedIndex]) {
            e.preventDefault();
            go(items[selectedIndex]);
        }
    };

    return (
        <div className="cmdk-backdrop" onMouseDown={onClose}>
            <div className="cmdk" data-active-switcher={activeOnly ? '' : undefined} onMouseDown={(e) => e.stopPropagation()}
                onKeyDown={(e) => { if (e.key === 'Escape') onClose(); }} role="dialog" aria-modal="true" aria-label={activeOnly ? 'Projetos ativos' : 'Ir para'}>
                {activeOnly && <h2 className="cmdk-heading">Projetos ativos</h2>}
                <div className="cmdk-input-row">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
                    <input autoFocus className="cmdk-input" role="combobox" aria-expanded="true" aria-controls={listId}
                        aria-activedescendant={items.length ? `${listId}-${items[selectedIndex].key}` : undefined}
                        aria-label={activeOnly ? 'Filtrar projetos ativos' : 'Buscar no Cockpit'}
                        placeholder={activeOnly ? 'Filtrar por projeto ou frente…' : 'Ir para espaço, branch ou tela…'}
                        value={query} onChange={(e) => setQuery(e.target.value)} onKeyDown={onKeyDown} />
                    <kbd className="kbd">esc</kbd>
                </div>
                <div className="cmdk-list" id={listId} role="listbox" aria-label={activeOnly ? 'Projetos ativos' : 'Resultados da busca'} ref={listRef}>
                    {items.length === 0 && <p className="space-empty">{activeOnly && !query.trim() ? 'Nenhum projeto ativo agora.' : 'Nada encontrado.'}</p>}
                    {items.map((it, i) => (
                        <button
                            key={it.key}
                            type="button"
                            id={`${listId}-${it.key}`}
                            role="option"
                            aria-selected={i === selectedIndex}
                            className="cmdk-item"
                            data-selected={i === selectedIndex ? '' : undefined}
                            onMouseEnter={commitOnRelease ? undefined : () => setIndex(i)}
                            onClick={() => go(it)}
                        >
                            {it.space ? <SpaceAvatar name={it.space} size={18} /> : <span className="cmdk-page-icon">→</span>}
                            <span className="cmdk-label">{it.label}</span>
                            <span className="cmdk-sub">{it.sub}</span>
                            {activeOnly ? (
                                <span className="cmdk-state">
                                    {it.current ? 'Atual' : it.online && it.status === 'idle' ? 'Online' : STATUS_LABEL[it.status]}
                                </span>
                            ) : it.status && it.status !== 'idle' && <span className="status-dot" data-status={it.status} title={STATUS_LABEL[it.status]} />}
                        </button>
                    ))}
                </div>
                {activeOnly && (
                    <div className="cmdk-footer">
                        <span><kbd className="kbd">↑ ↓</kbd> Selecionar</span>
                        {commitOnRelease ? <span>Solte Ctrl ou Shift para abrir</span> : <span><kbd className="kbd">Enter</kbd> Abrir</span>}
                    </div>
                )}
            </div>
        </div>
    );
}
