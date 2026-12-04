import ApprovalModal from '@/Components/ApprovalModal';
import ClaudeAccountsMenu from '@/Components/ClaudeAccountsMenu';
import useCockpitRemote from '@/lib/useCockpitRemote';
import { NotificationBell, Toaster, useAgentFeed } from '@/Components/notifications/NotificationCenter';
import SpaceAvatar from '@/Components/sidebar/SpaceAvatar';
import Logo from '@/Components/ui/Logo';
import CommandPalette from '@/Components/sidebar/CommandPalette';
import { setDockSlot } from '@/assistant/dockSlot';
import { useNotifications } from '@/Components/notifications/store';
import { setAppBadge, useInstallPrompt } from '@/pwa';
import { SpacesPopover } from '@/Components/sidebar/SpacesPopover';
import * as Popover from '@radix-ui/react-popover';
import { activeCount, currentProjectId, findFolder, folders, folderStatus, spaceLead, spaceStatus, statusText, usePinnedSpaces } from '@/Components/sidebar/spaces';
import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const Caret = () => (
    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" style={{ opacity: 0.6 }}><path d="M6 9l6 6 6-6" /></svg>
);

const ICONS = {
    settings: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round">
            <path d="M4 7h10M18 7h2M4 17h4M12 17h8" />
            <circle cx="16" cy="7" r="2" />
            <circle cx="10" cy="17" r="2" />
        </svg>
    ),
    spaces: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round">
            <path d="M12 3l8 4.5-8 4.5-8-4.5L12 3z" />
            <path d="M4 12l8 4.5 8-4.5" />
            <path d="M4 16.5L12 21l8-4.5" />
        </svg>
    ),
    workspace: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinejoin="round">
            <rect x="3" y="4" width="8" height="7" rx="1.5" />
            <rect x="13" y="4" width="8" height="7" rx="1.5" />
            <rect x="3" y="13" width="8" height="7" rx="1.5" />
            <rect x="13" y="13" width="8" height="7" rx="1.5" />
        </svg>
    ),
    services: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
            <ellipse cx="12" cy="6" rx="7" ry="3" />
            <path d="M5 6v6c0 1.7 3.1 3 7 3s7-1.3 7-3V6" />
            <path d="M5 12v6c0 1.7 3.1 3 7 3s7-1.3 7-3v-6" />
        </svg>
    ),
    integrations: (
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
            <path d="M9 3v4M15 3v4M6 7h12v4a6 6 0 01-12 0V7z" />
            <path d="M12 17v4" />
        </svg>
    ),
};

// Canto superior esquerdo: navegação do Cockpit (sem conta — roda só local).
function AppMenu({ path, totalActive }) {
    const onSpaces = path === '/' || path === '' || path.startsWith('/projects') || path.startsWith('/provisions');
    const items = [
        { label: 'Espaços', icon: ICONS.spaces, href: route('dashboard'), active: onSpaces, badge: totalActive },
        { label: 'Workspace', icon: ICONS.workspace, href: route('workspace'), active: path === '/workspace' },
        { label: 'Serviços', icon: ICONS.services, href: route('services.index'), active: path === '/services' },
        { label: 'Integrações', icon: ICONS.integrations, href: route('integrations.index'), active: path === '/integrations' },
        { label: 'Configurações', icon: ICONS.settings, href: route('settings.index'), active: path === '/settings' },
    ];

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
                    {items.map((item) => (
                        <Popover.Close asChild key={item.label}>
                            <Link href={item.href} className="menu-item app-menu-item" data-active={item.active ? '' : undefined}>
                                {item.icon}
                                <span style={{ flex: 1 }}>{item.label}</span>
                                {item.badge > 0 && <span className="nav-pill">{item.badge}</span>}
                            </Link>
                        </Popover.Close>
                    ))}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

// Espaços fixados (alfinete no seletor de espaço) como atalhos no topo,
// ao lado da busca.
function PinnedSpaces({ spaces, currentSpaceId }) {
    if (spaces.length === 0) return null;

    return (
        <nav className="topbar-pins">
            {spaces.map((space) => {
                const status = spaceStatus(space);

                return (
                    <Link
                        key={space.id}
                        href={route('projects.show', space.id)}
                        className="topbar-pin"
                        data-current={String(space.id) === currentSpaceId ? '' : undefined}
                        title={`${space.name} — ${statusText(spaceLead(space))}`}
                    >
                        <SpaceAvatar name={space.name} size={16} />
                        <span className="topbar-pin-name">{space.name}</span>
                        {status !== 'idle' && status !== 'stopped' && <span className="status-dot" data-status={status} />}
                    </Link>
                );
            })}
        </nav>
    );
}

/**
 * Shell sem lateral. "Espaços" = projetos raiz (repositórios); dentro de
 * cada um, o checkout principal + instâncias (worktrees). O seletor do
 * topo lista todos; os fixados ficam como atalhos ao lado dele. Status ao
 * vivo e notificações vêm de useAgentFeed (canal `projects`, evento
 * agent-session.updated).
 */
export default function AuthenticatedLayout({ header, crumbs, children }) {
    const { spaces: sharedSpaces = [] } = usePage().props;
    const url = usePage().url;
    const path = url.split('?')[0];
    const currentId = currentProjectId(path);

    const { spaces, toasts, dismissToast } = useAgentFeed(sharedSpaces, currentId);
    useCockpitRemote();

    const currentSpace = spaces.find((sp) => folders(sp).some((f) => f.id === currentId));
    const currentSpaceId = currentSpace ? String(currentSpace.id) : null;

    const totalActive = spaces.reduce((n, s) => n + activeCount(s), 0);

    const [pinned] = usePinnedSpaces();
    const pinnedSpaces = spaces.filter((s) => pinned.includes(String(s.id)));

    // Breadcrumb do topo: Cockpit / espaço ▾ / pasta.
    const here = currentId ? findFolder(spaces, currentId) : null;
    const [paletteOpen, setPaletteOpen] = useState(false);
    const { canInstall, install } = useInstallPrompt();
    // Ícone do app instalado mostra os avisos não lidos, igual ao sino.
    const unread = useNotifications().filter((n) => !n.read).length;
    useEffect(() => setAppBadge(unread), [unread]);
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
                    <AppMenu path={path} totalActive={totalActive} />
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
                    {/* Página do espaço manda os próprios seletores (frente, branch). */}
                    {crumbs ?? (here && (
                        <>
                            <span className="crumb-sep">/</span>
                            <span className="crumb-leaf">
                                <span className="status-dot" data-status={folderStatus(here.folder)} title={statusText(here.folder)} />
                                {here.folder.id === here.space.id ? 'principal' : here.folder.branch || here.folder.name}
                            </span>
                        </>
                    ))}
                </div>

                <div className="topbar-right">
                    <PinnedSpaces spaces={pinnedSpaces} currentSpaceId={currentSpaceId} />
                    <button type="button" className="topbar-search" onClick={() => setPaletteOpen(true)}>
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
                        <span>Buscar</span>
                        <kbd className="kbd">Ctrl K</kbd>
                    </button>
                    <ClaudeAccountsMenu />
                    {totalActive > 0 && (
                        <span className="topbar-live" title="Agentes em execução agora">
                            <span className="status-dot" data-status="running" /> {totalActive} em execução
                        </span>
                    )}
                    {/* O dock (montado uma vez, app.jsx) aparece aqui. */}
                    <span ref={setDockSlot} className="assistant-dock-slot" />
                    {canInstall && (
                        <button type="button" className="topbar-icon-btn" title="Instalar o Cockpit como app (janela própria, ícone e avisos)" aria-label="Instalar o Cockpit como app" onClick={install}>
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d="M12 3v12M7 10l5 5 5-5" /><path d="M5 21h14" /></svg>
                        </button>
                    )}
                    <NotificationBell />
                </div>
            </header>

            <main className="shell-main">
                {header && <div className="page" style={{ paddingBottom: 0 }}>{header}</div>}
                {children}
            </main>

            <CommandPalette spaces={spaces} open={paletteOpen} onClose={() => setPaletteOpen(false)} />
            <Toaster toasts={toasts} onDismiss={dismissToast} />
            <ApprovalModal />
        </div>
    );
}
