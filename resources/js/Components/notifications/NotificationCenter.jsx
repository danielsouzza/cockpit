import SpaceAvatar from '@/Components/sidebar/SpaceAvatar';
import { STATUS_LABEL, applySessionUpdate, findFolder } from '@/Components/sidebar/spaces';
import * as Popover from '@radix-ui/react-popover';
import { router } from '@inertiajs/react';
import { getJson, xsrfHeader } from '@/lib/http';
import { notify, onNotificationOpen } from '@/pwa';
import { useCallback, useEffect, useRef, useState } from 'react';
import { clearNotifications, markAllRead, markRead, pushNotification, useNotifications } from './store';

// Status que merecem aviso: agente terminou (revisar) ou parou pedindo algo.
const NOTIFY = {
    awaiting_review: 'terminou',
    needs_input: 'está com dúvida',
    account_switched: 'trocou de conta do Claude',
    account_limited: 'bateu no limite da conta do Claude',
    direct_waiting: 'terminou e está esperando sua resposta',
};

function timeAgo(iso) {
    const s = Math.floor((Date.now() - new Date(iso).getTime()) / 1000);
    if (s < 60) return 'agora';
    if (s < 3600) return `${Math.floor(s / 60)} min`;
    if (s < 86400) return `${Math.floor(s / 3600)} h`;
    return `${Math.floor(s / 86400)} d`;
}

function go(n) {
    markRead(n.id);
    router.visit(route('projects.show', n.projectId));
}

/**
 * Escuta `agent-session.updated` no canal `projects`: mantém os status da
 * árvore de espaços ao vivo e dispara notificação (toast + navegador)
 * quando um agente termina ou fica com dúvida. Devolve a árvore viva.
 */
export function useAgentFeed(initialSpaces, currentId) {
    const [spaces, setSpaces] = useState(initialSpaces);
    const [toasts, setToasts] = useState([]);
    const spacesRef = useRef(spaces);
    spacesRef.current = spaces;
    const currentRef = useRef(currentId);
    currentRef.current = currentId;

    useEffect(() => setSpaces(initialSpaces), [initialSpaces]);

    const dismissToast = useCallback((id) => setToasts((t) => t.filter((x) => x.id !== id)), []);

    useEffect(() => {
        if (!window.Echo) return undefined;
        const channel = window.Echo.channel('projects');

        const onUpdated = (event) => {
            // O assistente de voz fala por conta própria (AssistantDock).
            if (event.is_assistant) return;

            const status = event.agent_session?.status;
            const found = findFolder(spacesRef.current, event.project_id);
            const prev = found?.folder.status;
            setSpaces((current) => applySessionUpdate(current, event.project_id, event.agent_session));

            if (!NOTIFY[status] || prev === status) return;

            const watching = currentRef.current === event.project_id && document.visibilityState === 'visible';
            const spaceName = event.parent_project_name ?? found?.space.name ?? event.project_name;
            const where = event.parent_project_id ? event.project_branch || event.project_name : 'principal';

            const session = event.agent_session;
            const n = pushNotification({
                key: `${session?.id}:${status}`,
                projectId: event.project_id,
                spaceName,
                where,
                status,
                summary: event.agent_session?.summary ?? null,
                read: watching,
            });

            // Terminou com você olhando: já foi visto, volta pra ocioso.
            if (watching && status === 'awaiting_review') {
                getJson(route('projects.seen', event.project_id), { method: 'POST', headers: xsrfHeader() }).catch(() => {});
            }

            // Toast sim em toda aba; notificação do sistema só da aba que gravou.
            if (watching) return;

            setToasts((t) => [n, ...t].slice(0, 4));
            window.setTimeout(() => dismissToast(n.id), 9000);

            if (n.fresh && document.visibilityState !== 'visible') {
                notify(`${spaceName} · ${where}`, {
                    body: `Agente ${NOTIFY[status]}${n.summary ? ` — ${n.summary}` : ''}`,
                    tag: `cockpit-${event.project_id}`,
                    data: { id: n.id, projectId: n.projectId, url: route('projects.show', n.projectId) },
                });
            }
        };

        // Conta do Claude no limite: trocou sozinha (ou não tinha outra livre).
        const onLimited = (event) => {
            const found = findFolder(spacesRef.current, event.project_id);
            const at = event.resets_at ? new Date(event.resets_at).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : null;
            const status = event.to ? 'account_switched' : 'account_limited';
            const n = pushNotification({
                key: `${event.project_id}:${status}:${event.resets_at}`,
                projectId: event.project_id,
                spaceName: found?.space.name ?? event.project_name,
                where: found && found.folder.id !== found.space.id ? found.folder.branch || found.folder.name : 'principal',
                status,
                summary: event.to ? `${event.from} no limite → ${event.to}` : `${event.from}${at ? ` · libera às ${at}` : ''}`,
                read: false,
            });
            setToasts((t) => [n, ...t].slice(0, 4));
            window.setTimeout(() => dismissToast(n.id), 12000);
        };

        // Conversa direta com o chat do projeto sem resposta no prazo (CheckDirectWait).
        const onDirectWaiting = (event) => {
            const found = findFolder(spacesRef.current, event.project_id);
            const n = pushNotification({
                key: `${event.project_id}:direct_waiting:${event.at}`,
                projectId: event.project_id,
                spaceName: found?.space.name ?? event.project_name,
                where: found && found.folder.id !== found.space.id ? found.folder.branch || found.folder.name : 'principal',
                status: 'direct_waiting',
                summary: null,
                read: false,
            });
            setToasts((t) => [n, ...t].slice(0, 4));
            window.setTimeout(() => dismissToast(n.id), 12000);

            if (n.fresh && document.visibilityState !== 'visible') {
                notify(n.spaceName, { body: event.text, tag: `cockpit-${event.project_id}`, data: { id: n.id, projectId: n.projectId, url: route('projects.show', n.projectId) } });
            }
        };

        channel.listen('.agent-session.updated', onUpdated);
        channel.listen('.claude-account.limited', onLimited);
        channel.listen('.direct-chat.waiting', onDirectWaiting);
        // Clicou na notificação do sistema: abre o projeto e marca como lida.
        const offOpen = onNotificationOpen((data) => data.projectId && go({ id: data.id, projectId: data.projectId }));
        return () => {
            offOpen();
            channel.stopListening('.agent-session.updated', onUpdated);
            channel.stopListening('.claude-account.limited', onLimited);
            channel.stopListening('.direct-chat.waiting', onDirectWaiting);
        };
    }, [dismissToast]);

    return { spaces, toasts, dismissToast };
}

export function Toaster({ toasts, onDismiss }) {
    if (toasts.length === 0) return null;

    return (
        <div className="toaster" role="status" aria-live="polite">
            {toasts.map((n) => (
                <div key={n.id} className="toast" data-status={n.status}>
                    <button type="button" className="toast-main" onClick={() => { onDismiss(n.id); go(n); }}>
                        <span className="status-dot" data-status={n.status} />
                        <span className="toast-text">
                            <span className="toast-title">{n.spaceName} <span className="toast-where">· {n.where}</span></span>
                            <span className="toast-body">Agente {NOTIFY[n.status]}{n.summary ? ` — ${n.summary}` : ''}</span>
                        </span>
                    </button>
                    <button type="button" className="toast-close" onClick={() => onDismiss(n.id)} aria-label="Fechar">×</button>
                </div>
            ))}
        </div>
    );
}

export function NotificationBell() {
    const items = useNotifications();
    const unread = items.filter((n) => !n.read).length;
    const [permission, setPermission] = useState(() => ('Notification' in window ? Notification.permission : 'unsupported'));

    const askPermission = () => Notification.requestPermission().then(setPermission);

    return (
        <Popover.Root onOpenChange={(open) => !open && unread > 0 && markAllRead()}>
            <Popover.Trigger asChild>
                <button type="button" className="topbar-icon-btn" title="Notificações">
                    <span className="nav-icon-wrap">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">
                            <path d="M6 8a6 6 0 1112 0c0 7 3 9 3 9H3s3-2 3-9" /><path d="M10.3 21a1.94 1.94 0 003.4 0" />
                        </svg>
                        {unread > 0 && <span className="nav-badge">{unread > 9 ? '9+' : unread}</span>}
                    </span>
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="end" sideOffset={8} collisionPadding={12} className="flyout notif-panel">
                    <div className="flyout-head">
                        <span className="flyout-title">Notificações</span>
                        {items.length > 0 && (
                            <button type="button" className="flyout-text-btn" onClick={clearNotifications}>Limpar</button>
                        )}
                    </div>

                    {permission === 'default' && (
                        <button type="button" className="notif-permission" onClick={askPermission}>
                            Ativar avisos do navegador
                        </button>
                    )}

                    <div className="flyout-body">
                        {items.length === 0 && <p className="space-empty">Nada por aqui. Aviso quando um agente terminar ou tiver dúvida.</p>}
                        {items.map((n) => (
                            <Popover.Close asChild key={n.id}>
                                <button type="button" className="notif-item" data-unread={n.read ? undefined : ''} onClick={() => go(n)}>
                                    <SpaceAvatar name={n.spaceName} size={22} />
                                    <span className="notif-text">
                                        <span className="notif-title">{n.spaceName} <span className="toast-where">· {n.where}</span></span>
                                        <span className="notif-body">{STATUS_LABEL[n.status] ?? NOTIFY[n.status]}{n.summary ? ` — ${n.summary}` : ''}</span>
                                    </span>
                                    <span className="notif-time">{timeAgo(n.at)}</span>
                                </button>
                            </Popover.Close>
                        ))}
                    </div>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
