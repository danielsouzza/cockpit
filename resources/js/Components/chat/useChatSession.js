import { nextPrompt, finishPrompt } from './promptDelivery';
import { useCallback, useEffect, useRef, useState } from 'react';

const HANDSHAKE_TIMEOUT = 45_000;
const RECONNECT_DELAYS = [250, 500, 1000, 2000, 4000, 5000, 5000];

/** WebSocket do chat de projeto e do assistente, com restauração de estado na reconexão. */
export function useChatSession(wsUrl, { onExit, onNotRunning, onReady, onDisconnected } = {}) {
    const [items, setItems] = useState(null);
    const submission = useRef(null);
    const [history, setHistory] = useState([]);
    const [state, setState] = useState(null);
    const [pending, setPending] = useState([]);
    const [draft, setDraft] = useState({}); // messageId -> { index -> { type, text } }
    const [error, setError] = useState(null);
    const [connection, setConnection] = useState(0);
    const [disconnected, setDisconnected] = useState(false);
    const wsRef = useRef(null);
    const streamId = useRef(null);
    const calls = useRef(new Map());
    const seq = useRef(0);
    const retry = useRef(0);
    const callbacks = useRef({ onExit, onNotRunning, onReady, onDisconnected });
    callbacks.current = { onExit, onNotRunning, onReady, onDisconnected };

    useEffect(() => {
        if (!wsUrl) return undefined;
        const ws = new WebSocket(wsUrl);
        wsRef.current = ws;
        let sessionEnded = false;
        let reconnectTimer;
        const handshakeTimer = setTimeout(() => {
            setError('O runner demorou para abrir a sessão do chat.');
            ws.close();
        }, HANDSHAKE_TIMEOUT);

        const finish = (accepted) => {
            submission.current?.(accepted);
            submission.current = null;
        };
        const closeCalls = () => {
            finish(false);
            for (const call of calls.current.values()) call.reject(new Error('Conexão fechada.'));
            calls.current.clear();
        };

        ws.onmessage = (event) => {
            const m = JSON.parse(event.data);
            if (wsUrl.includes('/v1/') && m.version !== 1) return;
            switch (m.type) {
                case 'hello':
                    clearTimeout(handshakeTimer);
                    retry.current = 0;
                    setDisconnected(false);
                    setHistory(m.history ?? []);
                    setItems(m.items ?? null);
                    setState(m.state);
                    setPending(m.pending);
                    setDraft(m.draft ?? {});
                    streamId.current = m.streamId ?? null;
                    callbacks.current.onReady?.();
                    break;
                case 'history':
                    setItems(m.items);
                    if (m.clearDraft) setDraft({});
                    break;
                case 'draft_delta':
                    setDraft((current) => {
                        const blocks = { ...current[m.id] };
                        const previous = blocks[m.index]?.text ?? '';
                        blocks[m.index] = { type: m.blockType, text: previous + m.text };
                        return { ...current, [m.id]: blocks };
                    });
                    break;
                case 'item':
                    setItems((previous) => {
                        const next = [...(previous ?? [])];
                        const index = next.findIndex(({ key }) => key === m.item.key);
                        if (index < 0) next.push(m.item);
                        else next[index] = m.item;
                        return next;
                    });
                    break;
                case 'accepted':
                    finish(true);
                    setState((current) => current && { ...current, busy: m.busy ?? current.busy });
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
                    finish(false);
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
                    const msg = m.entry ?? m.msg;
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

        ws.onclose = (event) => {
            clearTimeout(handshakeTimer);
            closeCalls();
            if (sessionEnded) return;
            if (!wsUrl.includes('/v1/') && !callbacks.current.onDisconnected) return;
            setState(null);
            setPending([]);
            if (event.code === 4000 || event.code === 4001) {
                setDisconnected(true);
                if (event.reason) setError(event.reason);
                return;
            }
            const delay = RECONNECT_DELAYS[retry.current++];
            if (delay === undefined) {
                setDisconnected(true);
                setError((current) => current ?? 'Conexão com o agente encerrada.');
                callbacks.current.onDisconnected?.();
            } else {
                reconnectTimer = setTimeout(() => setConnection((attempt) => attempt + 1), delay);
            }
        };

        return () => {
            clearTimeout(handshakeTimer);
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

    const submit = useCallback((message) => {
        if (submission.current) return false;
        return new Promise((resolve) => {
            submission.current = resolve;
            if (!send(message)) {
                submission.current = null;
                resolve(false);
            }
        });
    }, [send]);

    const [queue, setQueue] = useState([]);
    const [dispatching, setDispatching] = useState(false);
    const first = queue[0];
    const delivering = useRef(false);
    const enqueue = useCallback((message) => {
        setQueue((current) => [...current, { message, url: wsUrl }]);
        return true;
    }, [wsUrl]);

    useEffect(() => {
        if (delivering.current || !nextPrompt(queue, wsUrl, state, pending.length || disconnected)) return;
        delivering.current = true;
        setDispatching(true);
        const result = wsUrl.includes('/v1/') ? submit(first.message) : send(first.message);
        Promise.resolve(result).then((accepted) => {
            delivering.current = false;
            setDispatching(false);
            setQueue((current) => finishPrompt(current, first, accepted));
        });
    }, [queue, first, wsUrl, state, pending.length, disconnected, submit, send]);

    const promptQueue = {
        count: queue.length, failed: first?.failed, dispatching,
        retry: () => setQueue(([head, ...rest]) => [{ ...head, failed: false }, ...rest]),
        remove: () => setQueue((current) => current.slice(1)),
        preview: first?.message.preview,
    };

    const reconnect = useCallback(() => {
        retry.current = 0;
        setDisconnected(false);
        setError(null);
        setConnection((attempt) => attempt + 1);
    }, []);

    return { enqueue, promptQueue, items, history, state, pending, draft, error, setError, send, submit, rpc, disconnected, reconnect };
}
