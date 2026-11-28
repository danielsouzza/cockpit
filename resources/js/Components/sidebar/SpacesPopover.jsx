import * as Popover from '@radix-ui/react-popover';
import { Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import SpaceTree from './SpaceTree';
import { activeCount, usePinnedSpaces } from './spaces';

/**
 * Lista de todos os espaços → pastas, com busca e alfinete (fixar na
 * lateral). Aberto pelo seletor de espaço da barra do topo; já vem
 * expandido o espaço atual e os com agente ativo.
 */
function SpacesPanel({ spaces, currentId, close }) {
    const [query, setQuery] = useState('');
    const [expanded, setExpanded] = useState(null);
    const [pinned, togglePin] = usePinnedSpaces();

    const defaults = useMemo(
        () =>
            spaces
                .filter((s) => activeCount(s) > 0 || s.id === currentId || (s.instances ?? []).some((i) => i.id === currentId))
                .map((s) => String(s.id)),
        [spaces, currentId],
    );

    const q = query.trim().toLowerCase();
    const filtered = q
        ? spaces.filter((s) => [s.name, s.slug, ...(s.instances ?? []).map((i) => i.branch || i.name)].some((t) => (t ?? '').toLowerCase().includes(q)))
        : spaces;

    return (
        <>
            <div className="flyout-head">
                <span className="flyout-title">Espaços</span>
                <Link href={route('projects.new')} className="flyout-icon-btn" title="Novo espaço" onClick={close}>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><path d="M12 5v14M5 12h14" /></svg>
                </Link>
            </div>

            {spaces.length > 6 && (
                <input className="input flyout-search" placeholder="Buscar espaço ou branch…" value={query} onChange={(e) => setQuery(e.target.value)} autoFocus />
            )}

            <div className="flyout-body">
                <SpaceTree
                    spaces={filtered}
                    value={q ? filtered.map((s) => String(s.id)) : expanded ?? defaults}
                    onValueChange={setExpanded}
                    currentId={currentId}
                    onNavigate={close}
                    pinned={pinned}
                    onTogglePin={togglePin}
                />
            </div>

            <Link href={route('dashboard')} className="flyout-foot" onClick={close}>
                Ver todos os espaços →
            </Link>
        </>
    );
}

export function SpacesPopover({ spaces, currentId, children }) {
    const [open, setOpen] = useState(false);

    return (
        <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Trigger asChild>{children}</Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="start" sideOffset={8} collisionPadding={12} className="flyout">
                    <SpacesPanel spaces={spaces} currentId={currentId} close={() => setOpen(false)} />
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
