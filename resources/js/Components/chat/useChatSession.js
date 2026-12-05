import { useCallback, useEffect, useRef, useState } from 'react';

const RECONNECT_DELAYS = [250, 500, 1000, 2000, 4000, 5000, 5000];

/**
 * Conexão com o `claude` em modo chat (agent-runner /ws/chat/:id — ver
 * agent-runner/src/chatRegistry.mjs). Guarda a conversa, o estado da
 * sessão, permissões pendentes e o texto em stream; `rpc` chama as
 * operações do menu / e dos painéis.
 */
export function useChatSession(wsUrl, { onExit, onNotRunning, onReady, onDisconnected } = {}) {
    const [history, setHistory] = useState([]);
    const [state, setState] = useState(null);
    const [pending, setPending] = useState([]);
    const [draft, setDraft] = useState({}); // messageId -> { index -> { type, text } }
    const [error, setError] = useState(null);
    const [connection, setConnection] = useState(0);
    const wsRef = useRef(null);
    const streamId = useRef(null);
    const calls = useRef(new Map());
    const seq = useRef(0);
    const retry = useRef(0);
    const callbacks = useRef({ onExit, onNotRunning, onReady, onDisconnected });
    callbacks.current = { onExit, onNotRunning, onReady, onDisconnected };

    useEffect(() => {
        const ws = new WebSocket(wsUrl);
        wsRef.current = ws;
        let sessionEnded = false;
        let reconnectTimer;

        const closeCalls = () => {
            for (const call of calls.current.values()) call.reject(new Error('Conexão fechada.'));
            calls.current.clear();
        };

        ws.onmessage = (event) => {
            const m = JSON.parse(event.data);
            switch (m.type) {
                case 'hello':
                    retry.current = 0;
                    setHistory(m.history);
                    setState(m.state);
                    setPending(m.pending);
                    setDraft({});
                    callbacks.current.onReady?.();
                    break;
                case 'state':
                    setState(m.state);
                    break;
                case 'permission':
                    setPending((p) => [...p.filter((r) => r.id !== m.request.id), m.request]);
                    break;
                case 'permission_resolved':
                    setPending((p) => p.filter((r) => r.id !== m.id));
                    break;
                case 'rpc_result': {
                    const call = calls.current.get(m.rid);
                    calls.current.delete(m.rid);
                    if (call) m.ok ? call.resolve(m.data) : call.reject(new Error(m.error));
                    break;
                }
                case 'error':
                    setError(m.message);
                    break;
                case 'exit':
                    sessionEnded = true;
                    callbacks.current.onExit?.();
                    break;
                case 'not_running':
                    sessionEnded = true;
                    callbacks.current.onNotRunning?.();
                    break;
                case 'sdk': {
                    const msg = m.msg;
                    if (msg.type === 'stream_event') {
                        const ev = msg.event;
                        if (ev?.type === 'message_start') streamId.current = ev.message?.id ?? null;
                        const id = streamId.current;
                        if (id && ev?.type === 'content_block_start') {
                            setDraft((d) => ({ ...d, [id]: { ...(d[id] ?? {}), [ev.index]: { type: ev.content_block?.type, text: '' } } }));
                        }
                        if (id && ev?.type === 'content_block_delta') {
                            const piece = ev.delta?.text ?? ev.delta?.thinking ?? '';
                            if (piece) {
                                setDraft((d) => {
                                    const blocks = { ...(d[id] ?? {}) };
                                    const cur = blocks[ev.index] ?? { type: ev.delta?.type === 'thinking_delta' ? 'thinking' : 'text', text: '' };
                                    blocks[ev.index] = { ...cur, text: cur.text + piece };
                                    return { ...d, [id]: blocks };
                                });
                            }
                        }
                        return;
                    }
                    setHistory((h) => [...h, msg]);
                    if (msg.type === 'result') setDraft({});
                    break;
                }
            }
        };

        ws.onclose = () => {
            closeCalls();
            if (sessionEnded || !callbacks.current.onDisconnected) return;
            setState(null);
            setPending([]);
            const delay = RECONNECT_DELAYS[retry.current++];
            if (delay === undefined) {
                callbacks.current.onDisconnected();
            } else {
                reconnectTimer = setTimeout(() => setConnection((attempt) => attempt + 1), delay);
            }
        };

        return () => {
            clearTimeout(reconnectTimer);
            ws.onmessage = ws.onclose = null;
            closeCalls();
            ws.close();
        };
    }, [wsUrl, connection]);

    const send = useCallback((payload) => {
        const ws = wsRef.current;
        if (ws?.readyState !== WebSocket.OPEN) return false;
        ws.send(JSON.stringify(payload));
        return true;
    }, []);

    const rpc = useCallback(
        (op, args = {}) =>
            new Promise((resolve, reject) => {
                const rid = ++seq.current;
                calls.current.set(rid, { resolve, reject });
                if (!send({ type: 'rpc', rid, op, args })) {
                    calls.current.delete(rid);
                    reject(new Error('Sem conexão.'));
                }
            }),
        [send],
    );

    return { history, state, pending, draft, error, setError, send, rpc };
}
