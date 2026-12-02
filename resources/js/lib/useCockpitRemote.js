import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';

/**
 * Toda página do Cockpit fica ligada no agent-runner (/ws/cockpit). Quando
 * o Claude de um projeto usa uma tool preview_* e o preview desse projeto
 * não está aberto, a página usada por último recebe `open-preview` e vai
 * pro projeto com o preview visível (ver agent-runner/src/previewBridge.mjs).
 */
export default function useCockpitRemote() {
    const { agentRunner } = usePage().props;
    const ws = agentRunner?.ws;
    const token = agentRunner?.token;

    useEffect(() => {
        if (!ws || !token) return undefined;
        let socket;
        let retry;
        let closed = false;

        const markActive = () => socket?.readyState === WebSocket.OPEN && socket.send(JSON.stringify({ type: 'active' }));

        const connect = () => {
            socket = new WebSocket(`${ws}/ws/cockpit?token=${encodeURIComponent(token)}`);
            socket.onopen = () => document.hasFocus() && markActive();
            socket.onmessage = (event) => {
                let msg;
                try {
                    msg = JSON.parse(event.data);
                } catch {
                    return;
                }
                if (msg.type === 'open-preview' && msg.path) {
                    router.visit(route('projects.open', { path: msg.path }));
                }
            };
            socket.onclose = () => {
                if (!closed) retry = setTimeout(connect, 3000);
            };
        };

        window.addEventListener('focus', markActive);
        connect();

        return () => {
            closed = true;
            clearTimeout(retry);
            window.removeEventListener('focus', markActive);
            socket?.close();
        };
    }, [ws, token]);
}
