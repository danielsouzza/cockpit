import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * Conexão com o `claude` em modo chat (agent-runner /ws/chat/:id — ver
 * agent-runner/src/chatRegistry.mjs). Guarda a conversa, o estado da
 * sessão, permissões pendentes e o texto em stream; `rpc` chama as
 * operações do menu / e dos painéis.
 */
export function useChatSession(wsUrl, { onExit, onNotRunning } = {}) {
    const [history, setHistory] = useState([]);
    const [state, setState] = useState(null);
    const [pending, setPending] = useState([]);
    const [draft, setDraft] = useState({}); // messageId -> { index -> { type, text } }
    const [error, setError] = useState(null);
    const wsRef = useRef(null);
    const streamId = useRef(null);
    const calls = useRef(new Map());
    const seq = useRef(0);
    const callbacks = useRef({ onExit, onNotRunning });
    callbacks.current = { onExit, onNotRunning };

    useEffect(() => {
        const ws = new WebSocket(wsUrl);
        wsRef.current = ws;

        ws.onmessage = (event) => {
            const m = JSON.parse(event.data);
            switch (m.type) {
                case 'hello':
                    setHistory(m.history);
                    setState(m.state);
                    setPending(m.pending);
                    setDraft({});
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
                    callbacks.current.onExit?.();
                    break;
                case 'not_running':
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
            for (const call of calls.current.values()) call.reject(new Error('Conexão fechada.'));
            calls.current.clear();
        };

        return () => ws.close();
    }, [wsUrl]);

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
