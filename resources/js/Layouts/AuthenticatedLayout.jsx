import { NotificationBell, Toaster, useAgentFeed } from '@/Components/notifications/NotificationCenter';
import SpaceAvatar from '@/Components/sidebar/SpaceAvatar';
import Logo from '@/Components/ui/Logo';
import CommandPalette from '@/Components/sidebar/CommandPalette';
import { SpacesPopover } from '@/Components/sidebar/SpacesPopover';
import * as Popover from '@radix-ui/react-popover';
import SpaceTree from '@/Components/sidebar/SpaceTree';
import { STATUS_LABEL, activeCount, currentProjectId, findFolder, spaceStatus, usePinnedSpaces } from '@/Components/sidebar/spaces';
import { Link, usePage } from '@inertiajs/react';
import { forwardRef, useEffect, useMemo, useState } from 'react';

const COLLAPSE_KEY = 'cockpit:sidebar-collapsed';
const OPEN_SPACES_KEY = 'cockpit:sidebar-open-spaces';

function load(key, fallback) {
    try {
        const raw = window.localStorage.getItem(key);
        return raw === null ? fallback : JSON.parse(raw);
    } catch {
        return fallback;
    }
}

function save(key, value) {
    try {
        window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // storage bloqueado — só não lembra entre páginas
    }
}

const ICONS = {
    spaces: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinejoin="round">
            <path d="M12 3l8 4.5-8 4.5-8-4.5L12 3z" />
            <path d="M4 12l8 4.5 8-4.5" />
            <path d="M4 16.5L12 21l8-4.5" />
        </svg>
    ),
    integrations: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6">
            <path d="M9 3v4M15 3v4M6 7h12v4a6 6 0 01-12 0V7z" />
            <path d="M12 17v4" />
        </svg>
    ),
    services: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6">
            <ellipse cx="12" cy="6" rx="7" ry="3" />
            <path d="M5 6v6c0 1.7 3.1 3 7 3s7-1.3 7-3V6" />
            <path d="M5 12v6c0 1.7 3.1 3 7 3s7-1.3 7-3v-6" />
        </svg>
    ),
    routines: (
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6">
            <circle cx="12" cy="12" r="9" />
            <path d="M12 7v5l4 2" />
        </svg>
    ),
    plus: (
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><path d="M12 5v14M5 12h14" /></svg>
    ),
};

const NavItem = forwardRef(function NavItem({ icon, label, active, href, disabled, collapsed, badge, ...rest }, ref) {
    const content = (
        <>
            <span className="nav-icon-wrap">
                {icon}
                {badge > 0 && collapsed && <span className="nav-badge nav-badge-live">{badge}</span>}
            </span>
            {!collapsed && <span className="nav-label">{label}</span>}
            {!collapsed && badge > 0 && <span className="nav-pill" title={`${badge} com agente ativo`}>{badge}</span>}
        </>
    );

    if (disabled) {
        return (
            <span ref={ref} className="nav-item" data-disabled="" data-collapsed={collapsed ? '' : undefined} title="Em breve">
                {content}
            </span>
        );
    }

    return (
        <Link
            ref={ref}
            href={href}
            className="nav-item"
            data-active={active ? '' : undefined}
            data-collapsed={collapsed ? '' : undefined}
            title={collapsed ? label : undefined}
            {...rest}
        >
            {content}
        </Link>
    );
});

const Caret = () => (
    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" style={{ opacity: 0.6 }}><path d="M6 9l6 6 6-6" /></svg>
);

// Canto superior esquerdo: menu do Cockpit (sem conta — roda só local).
function AppMenu() {
    return (
        <Popover.Root>
            <Popover.Trigger asChild>
                <button type="button" className="crumb-btn">
                    <Logo size={20} />
                    <span className="crumb-text">Cockpit</span>
                    <Caret />
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="start" sideOffset={8} className="flyout menu">
                    <Popover.Close asChild><Link href={route('dashboard')} className="menu-item">Espaços</Link></Popover.Close>
                    <Popover.Close asChild><Link href={route('services.index')} className="menu-item">Serviços</Link></Popover.Close>
                    <Popover.Close asChild><Link href={route('integrations.index')} className="menu-item">Integrações</Link></Popover.Close>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

/**
 * Shell com a lateral. "Espaços" = projetos raiz (repositórios); dentro
 * de cada um, o checkout principal + instâncias (worktrees). Hover no
 * seletor do topo lista todos; a lateral mostra só os fixados. Status ao vivo e notificações vêm de
 * useAgentFeed (canal `projects`, evento agent-session.updated).
 */
export default function AuthenticatedLayout({ header, children }) {
    const { spaces: sharedSpaces = [] } = usePage().props;
    const url = usePage().url;
    const path = url.split('?')[0];
    const currentId = currentProjectId(path);
    const onSpaces = path === '/' || path === '' || path.startsWith('/projects') || path.startsWith('/provisions');

    const { spaces, toasts, dismissToast } = useAgentFeed(sharedSpaces, currentId);

    const [collapsed, setCollapsed] = useState(() => load(COLLAPSE_KEY, false) === true || window.localStorage?.getItem(COLLAPSE_KEY) === '1');
    useEffect(() => save(COLLAPSE_KEY, collapsed), [collapsed]);

    // Espaço da página atual sempre aberto na lista fixa.
    const currentSpaceId = useMemo(() => {
        const s = spaces.find((sp) => sp.id === currentId || (sp.instances ?? []).some((i) => i.id === currentId));
        return s ? String(s.id) : null;
    }, [spaces, currentId]);

    const [openSpaces, setOpenSpaces] = useState(() => load(OPEN_SPACES_KEY, []));
    useEffect(() => {
        if (currentSpaceId && !openSpaces.includes(currentSpaceId)) {
            setOpenSpaces((o) => [...o, currentSpaceId]);
        }
    }, [currentSpaceId]); // eslint-disable-line react-hooks/exhaustive-deps
    useEffect(() => save(OPEN_SPACES_KEY, openSpaces), [openSpaces]);

    const totalActive = spaces.reduce((n, s) => n + activeCount(s), 0);

    // Lateral = só os fixados (o flyout do hover já lista todos).
    const [pinned, togglePin] = usePinnedSpaces();
    const pinnedSpaces = spaces.filter((s) => pinned.includes(String(s.id)));

    // Breadcrumb do topo: Cockpit / espaço ▾ / pasta.
    const here = currentId ? findFolder(spaces, currentId) : null;
    const [paletteOpen, setPaletteOpen] = useState(false);
    useEffect(() => {
        const onKey = (e) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setPaletteOpen((o) => !o);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    return (
        <div className="shell">
            <header className="topbar">
                <div className="topbar-crumbs">
                    <AppMenu />
                    <span className="crumb-sep">/</span>
                    <SpacesPopover spaces={spaces} currentId={currentId}>
                        <button type="button" className="crumb-btn">
                            {here ? (
                                <>
                                    <SpaceAvatar name={here.space.name} size={18} />
                                    <span className="crumb-text">{here.space.name}</span>
                                </>
                            ) : (
                                <span className="crumb-text">Todos os espaços</span>
                            )}
                            <Caret />
                        </button>
                    </SpacesPopover>
                    {here && (
                        <>
                            <span className="crumb-sep">/</span>
                            <span className="crumb-leaf">
                                <span className="status-dot" data-status={here.folder.status} />
                                {here.folder.id === here.space.id ? 'principal' : here.folder.branch || here.folder.name}
                            </span>
                        </>
                    )}
                </div>

                <div className="topbar-right">
                    <button type="button" className="topbar-search" onClick={() => setPaletteOpen(true)}>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
                        <span>Buscar</span>
                        <kbd className="kbd">Ctrl K</kbd>
                    </button>
                    {totalActive > 0 && (
                        <span className="topbar-live" title="Agentes ativos agora">
                            <span className="status-dot" data-status="running" /> {totalActive} ativo{totalActive > 1 ? 's' : ''}
                        </span>
                    )}
                    <NotificationBell />
                </div>
            </header>

            <div className="shell-body">
                <aside className="sidebar" data-collapsed={collapsed ? '' : undefined}>
                    {!collapsed && <div className="sidebar-label">Workspace</div>}
                    <nav className="sidebar-nav">
                        <NavItem icon={ICONS.spaces} label="Espaços" active={onSpaces} href={route('dashboard')} collapsed={collapsed} badge={totalActive} />
                        <NavItem icon={ICONS.services} label="Serviços" active={path === '/services'} href={route('services.index')} collapsed={collapsed} />
                        <NavItem icon={ICONS.integrations} label="Integrações" active={path === '/integrations'} href={route('integrations.index')} collapsed={collapsed} />
                        <NavItem icon={ICONS.routines} label="Rotinas" disabled collapsed={collapsed} />
                    </nav>

                    {pinnedSpaces.length > 0 ? (
                        <div className="sidebar-section">
                            {!collapsed ? (
                                <>
                                    <div className="sidebar-label">Fixados</div>
                                    <div className="sidebar-scroll">
                                        <SpaceTree
                                            spaces={pinnedSpaces}
                                            value={openSpaces}
                                            onValueChange={setOpenSpaces}
                                            currentId={currentId}
                                            pinned={pinned}
                                            onTogglePin={togglePin}
                                        />
                                    </div>
                                </>
                            ) : (
                                <div className="sidebar-scroll sidebar-avatars">
                                    {pinnedSpaces.map((space) => {
                                        const status = spaceStatus(space);
                                        const isCurrent = String(space.id) === currentSpaceId;

                                        return (
                                            <Link
                                                key={space.id}
                                                href={route('projects.show', space.id)}
                                                className="sidebar-avatar-link"
                                                data-current={isCurrent ? '' : undefined}
                                                title={`${space.name} — ${STATUS_LABEL[status]}`}
                                            >
                                                <SpaceAvatar name={space.name} size={22} />
                                                {status !== 'idle' && <span className="status-dot sidebar-avatar-dot" data-status={status} />}
                                            </Link>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    ) : (
                        <div className="sidebar-spacer">
                            {!collapsed && <p className="sidebar-hint">Abra o seletor de espaço no topo e use o alfinete pra fixar um espaço aqui.</p>}
                        </div>
                    )}

                    <div className="sidebar-foot">
                        <button
                            type="button"
                            className="nav-item nav-item-muted"
                            data-collapsed={collapsed ? '' : undefined}
                            onClick={() => setCollapsed((c) => !c)}
                            title={collapsed ? 'Expandir menu' : 'Recolher menu'}
                        >
                            <span className="nav-icon-wrap">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" style={{ transform: collapsed ? 'none' : 'scaleX(-1)' }}>
                                    <path d="M9 6l6 6-6 6" />
                                </svg>
                            </span>
                            {!collapsed && <span className="nav-label">Recolher</span>}
                        </button>
                    </div>
                </aside>

                <main className="shell-main">
                    {header && <div className="page" style={{ paddingBottom: 0 }}>{header}</div>}
                    {children}
                </main>
            </div>

            <CommandPalette spaces={spaces} open={paletteOpen} onClose={() => setPaletteOpen(false)} />
            <Toaster toasts={toasts} onDismiss={dismissToast} />
        </div>
    );
}
