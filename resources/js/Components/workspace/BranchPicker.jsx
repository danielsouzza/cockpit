import Spinner from '@/Components/Spinner';
import { BranchIcon, CheckIcon, ChevronDownIcon, SearchIcon } from '@/Components/ui/icons';
import { branchOptions, localName as toLocal } from '@/Components/workspace/branches';
import { router } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { useEffect, useMemo, useRef, useState } from 'react';


/**
 * Troca de branch da pasta: popover com busca (digita e Enter), setas
 * pra navegar, locais e remotas separadas. Branch já em uso por outra
 * frente (worktree) aparece mas não dá pra escolher — git não deixa a
 * mesma branch em duas pastas.
 */
export default function BranchPicker({ project, branch, baseBranches }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [cursor, setCursor] = useState(0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const listRef = useRef(null);

    const local = baseBranches?.local ?? [];
    const checkedOut = baseBranches?.checkedOut ?? [];
    const localName = (b) => toLocal(baseBranches, b);
    const all = useMemo(() => {
        const options = branchOptions(baseBranches);
        return options.includes(branch) ? options : [branch, ...options];
    }, [baseBranches, branch]);

    const q = query.trim().toLowerCase();
    const items = useMemo(() => {
        const matches = all.filter((b) => !q || b.toLowerCase().includes(q));
        const entry = (b) => ({ name: b, current: b === branch, inUse: b !== branch && checkedOut.includes(localName(b)), remote: !local.includes(b) && b !== branch });
        const locals = matches.filter((b) => local.includes(b) || b === branch).map(entry);
        const remotes = matches.filter((b) => !local.includes(b) && b !== branch).map(entry);
        return [...locals, ...remotes];
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [all, q, branch, checkedOut]);
    const selectable = items.filter((i) => !i.inUse && !i.current);

    useEffect(() => { setCursor(0); }, [q, open]);
    useEffect(() => {
        listRef.current?.querySelector('[data-cursor="true"]')?.scrollIntoView({ block: 'nearest' });
    }, [cursor]);

    const switchTo = (target) => {
        if (target === branch) return setOpen(false);
        setOpen(false);
        setQuery('');
        setBusy(true);
        setError(null);
        router.post(route('projects.branch.switch', project.id), { branch: target }, {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => setError(errors.branch ?? 'Falha ao trocar de branch.'),
            onFinish: () => setBusy(false),
        });
    };

    const onKeyDown = (e) => {
        if (e.key === 'ArrowDown') { e.preventDefault(); setCursor((c) => Math.min(c + 1, selectable.length - 1)); }
        if (e.key === 'ArrowUp') { e.preventDefault(); setCursor((c) => Math.max(c - 1, 0)); }
        if (e.key === 'Enter' && selectable[cursor]) { e.preventDefault(); switchTo(selectable[cursor].name); }
    };

    const firstRemote = items.findIndex((i) => i.remote);

    return (
        <>
            <Popover.Root open={open} onOpenChange={(v) => { setOpen(v); if (!v) setQuery(''); }}>
                <Popover.Trigger asChild>
                    <button type="button" className="branch-pill branch-trigger" disabled={busy} title="Trocar a branch desta pasta">
                        {busy ? <Spinner /> : <BranchIcon />}
                        <span className="branch-trigger-name">{branch}</span>
                        <ChevronDownIcon />
                    </button>
                </Popover.Trigger>
                <Popover.Portal>
                    <Popover.Content side="bottom" align="start" sideOffset={8} collisionPadding={12} className="flyout picker">
                        <div className="picker-search">
                            <SearchIcon />
                            <input autoFocus placeholder="Buscar branch…" value={query} onChange={(e) => setQuery(e.target.value)} onKeyDown={onKeyDown} />
                            <span className="kbd">↵</span>
                        </div>
                        <div className="picker-list" ref={listRef}>
                            {items.length === 0 && <p className="picker-empty">Nenhuma branch com “{query}”.</p>}
                            {items.map((item, i) => {
                                const pos = selectable.indexOf(item);
                                return (
                                    <div key={item.name}>
                                        {i === 0 && !item.remote && <div className="picker-group">Locais</div>}
                                        {i === firstRemote && <div className="picker-group">Remotas</div>}
                                        <button
                                            type="button"
                                            className="picker-item"
                                            data-cursor={pos === cursor}
                                            data-current={item.current}
                                            disabled={item.inUse}
                                            onMouseEnter={() => pos !== -1 && setCursor(pos)}
                                            onClick={() => switchTo(item.name)}
                                            title={item.inUse ? 'Em uso por outra frente (worktree)' : undefined}
                                        >
                                            <span className="picker-item-icon">{item.current ? <CheckIcon /> : <BranchIcon size={11} />}</span>
                                            <span className="picker-item-name">{item.name}</span>
                                            {item.current && <span className="tag tag-accent picker-tag">atual</span>}
                                            {item.inUse && <span className="tag tag-neutral picker-tag">em uso</span>}
                                        </button>
                                    </div>
                                );
                            })}
                        </div>
                        <div className="picker-foot">
                            <span><span className="kbd">↑</span> <span className="kbd">↓</span> navegar</span>
                            <span>{all.length} branches</span>
                        </div>
                    </Popover.Content>
                </Popover.Portal>
            </Popover.Root>
            {error && <span className="form-error" style={{ margin: 0 }}>{error}</span>}
        </>
    );
}
