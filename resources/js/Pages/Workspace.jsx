import Spinner from '@/Components/Spinner';
import AgentView from '@/Components/AgentView';
import SpaceAvatar from '@/Components/sidebar/SpaceAvatar';
import { applySessionUpdate, folderRows, folderStatus, spaceStatus, statusText } from '@/Components/sidebar/spaces';
import { COLS, DEFAULT_SIZE, MIN_H, MIN_W, ROWS, expandPanes, isValidPlacement, layout, splitPane } from '@/Components/workspace/gridLayout';
import Dialog from '@/Components/ui/Dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';

const PROJECT_MIME = 'application/x-cockpit-project';
const PANE_MIME = 'application/x-cockpit-pane';
const GHOST = 'ghost';
const ANIM_MS = 200;

const clamp = (v, min, max) => Math.min(max, Math.max(min, v));
const visit = { preserveScroll: true, preserveState: true, only: ['panes'] };
const pinnedFirst = (ids, byId) => [...ids].sort((a, b) => Number(!!byId.get(b)?.pinned) - Number(!!byId.get(a)?.pinned));

function Icon({ d, fill = 'none' }) {
    return (
        <svg width="13" height="13" viewBox="0 0 24 24" fill={fill} stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
            {d}
        </svg>
    );
}

const PIN = <><path d="M12 17v5" /><path d="M9 3h6l-1 6 4 4H6l4-4-1-6z" /></>;
const OPEN = <><path d="M14 4h6v6" /><path d="M20 4l-9 9" /><path d="M18 14v5a1 1 0 01-1 1H5a1 1 0 01-1-1V7a1 1 0 011-1h5" /></>;
const CLOSE = <path d="M6 6l12 12M18 6L6 18" />;

// Lista de espaços à esquerda: arrastar (ou clicar no +) põe a pasta na grade.
function Rail({ spaces, openIds, onAdd, onDragStart, onDragEnd }) {
    const row = (folder, label, sub) => {
        const added = openIds.has(folder.id);

        return (
            <div
                key={folder.id}
                className="ws-rail-folder"
                data-added={added ? '' : undefined}
                draggable
                onDragStart={(e) => {
                    e.dataTransfer.setData(PROJECT_MIME, String(folder.id));
                    e.dataTransfer.effectAllowed = 'copy';
                    onDragStart({ kind: 'project', id: folder.id });
                }}
                onDragEnd={onDragEnd}
                title={`${label}${sub ? ` · ${sub}` : ''} — ${statusText(folder)}`}
            >
                <span className="status-dot" data-status={folderStatus(folder)} />
                <span className="space-folder-label">{label}</span>
                {sub && <span className="space-folder-sub">{sub}</span>}
                {!added && (
                    <button type="button" className="ws-rail-add" onClick={() => onAdd(folder.id, label)} aria-label={`Adicionar ${label}`}>+</button>
                )}
            </div>
        );
    };

    return (
        <aside className="ws-rail">
            {spaces.length === 0 && <p className="space-empty">Nenhum espaço ainda.</p>}
            {spaces.map((space) => (
                <div key={space.id} className="ws-rail-space">
                    <div className="ws-rail-space-head">
                        <SpaceAvatar name={space.name} size={16} />
                        <span className="space-name">{space.name}</span>
                        <span className="status-dot" data-status={spaceStatus(space)} style={{ marginLeft: 'auto' }} />
                    </div>
                    {folderRows(space).map((r) => row(r.folder, r.label, r.sub))}
                </div>
            ))}
        </aside>
    );
}

function Pane({ pane, cell, hidden, zoomed, resizing, dragging, focused, nodeRef, wsBase, hookToken, agentRunnerHttpUrl, actions }) {
    const { project, agentSession } = pane;
    const [terminalState, setTerminalState] = useState('connecting');
    const [starting, setStarting] = useState(false);

    // Título da conversa e modelo: vêm do próprio chat (ChatView → onMeta).
    const [meta, setMeta] = useState(null);
    useEffect(() => {
        setTerminalState('connecting');
        setMeta(null);
    }, [agentSession?.id]);

    const status = agentSession?.status ?? 'idle';
    const chatTitle = meta ? (meta.title ?? 'Nova conversa') : null;
    const notConnected = terminalState === 'not_running' || terminalState === 'exited';

    // Conecta só depois que o servidor subiu o `claude` (senão: "sem processo" e segundo clique).
    const [attempt, setAttempt] = useState(0);
    const start = () => {
        setStarting(true);
        router.post(route('sessions.start', project.id), {}, {
            ...visit,
            onFinish: () => {
                setStarting(false);
                setTerminalState('connecting');
                setAttempt((n) => n + 1);
            },
        });
    };

    const style = zoomed
        ? { gridColumn: '1 / -1', gridRow: '1 / -1' }
        : cell
          ? { gridColumn: `${cell.x + 1} / span ${cell.w}`, gridRow: `${cell.y + 1} / span ${cell.h}` }
          : undefined;

    return (
        <section
            className="ws-pane"
            data-status={status}
            data-focused={focused ? '' : undefined}
            data-dragging={dragging ? '' : undefined}
            data-resizing={resizing ? '' : undefined}
            data-hidden={hidden ? '' : undefined}
            ref={nodeRef}
            style={style}
            onFocusCapture={actions.focus}
            onMouseDownCapture={actions.focus}
        >
            <header
                className="ws-pane-head"
                draggable={!zoomed}
                onDragStart={(e) => {
                    e.dataTransfer.setData(PANE_MIME, String(pane.id));
                    e.dataTransfer.effectAllowed = 'move';
                    // O quadro inteiro como imagem do arrasto, não só o cabeçalho.
                    if (nodeRef.current) e.dataTransfer.setDragImage(nodeRef.current, e.nativeEvent.offsetX, e.nativeEvent.offsetY);
                    actions.dragStart();
                }}
                onDragEnd={actions.dragEnd}
                onDoubleClick={(e) => {
                    if (e.target.closest('button, a')) return;
                    actions.zoom();
                }}
                title={zoomed ? 'Duplo clique ou Esc pra voltar' : 'Arraste pra mover · duplo clique pra ampliar'}
            >
                <span className="status-dot" data-status={status} title={statusText({ status, activity: agentSession?.activity })} />
                <div className="ws-pane-title">
                    <div className="ws-pane-where">
                        <span className="ws-pane-name">{project.name}</span>
                        {(project.folder ?? project.branch) && (
                            <span className="ws-pane-folder" title={project.path}>
                                {project.folder ? `› ${project.folder}` : project.branch}
                            </span>
                        )}
                    </div>
                    {agentSession && (chatTitle || agentSession.account || meta?.model) && (
                        <div className="ws-pane-meta">
                            {chatTitle && <span className="ws-pane-chat" title={chatTitle}>{chatTitle}</span>}
                            {agentSession.account && <span title="Conta do Claude">{agentSession.account}</span>}
                            {meta?.model && <span title="Modelo">{meta.model}</span>}
                        </div>
                    )}
                </div>
                <div className="ws-pane-actions">
                    {agentSession && notConnected && (
                        <button type="button" className="btn btn-secondary btn-xs" onClick={start} disabled={starting}>
                            {starting ? <Spinner /> : 'Reconectar'}
                        </button>
                    )}
                    <button
                        type="button"
                        className="space-pin"
                        data-pinned={pane.pinned ? '' : undefined}
                        aria-pressed={pane.pinned}
                        title={pane.pinned ? 'Desafixar' : 'Fixar'}
                        onClick={actions.togglePin}
                    >
                        <Icon d={PIN} fill={pane.pinned ? 'currentColor' : 'none'} />
                    </button>
                    <Link href={route('projects.show', project.id)} className="space-pin ws-pane-btn" title="Abrir espaço">
                        <Icon d={OPEN} />
                    </Link>
                    {!pane.pinned && (
                        <button type="button" className="space-pin ws-pane-btn" title="Remover" onClick={actions.remove}>
                            <Icon d={CLOSE} />
                        </button>
                    )}
                </div>
            </header>

            {agentSession && (status === 'running' || status === 'needs_input') && (
                <div className="ws-pane-state" data-status={status}>
                    <span>{status === 'running' ? `Trabalhando${agentSession.activity ? ` · ${agentSession.activity}` : '…'}` : 'Esperando você'}</span>
                </div>
            )}

            <div className="ws-pane-body">
                {!agentSession ? (
                    <div className="ws-pane-empty">
                        <button type="button" className="btn btn-primary btn-sm" onClick={start} disabled={starting}>
                            {starting ? <Spinner /> : 'Iniciar Claude'}
                        </button>
                    </div>
                ) : notConnected ? (
                    <div className="ws-pane-empty text-muted">
                        {terminalState === 'exited' ? 'Processo terminou.' : 'Sem processo rodando.'}
                    </div>
                ) : (
                    <AgentView
                        key={`${agentSession.id}-${attempt}`}
                        wsBase={wsBase}
                        sessionId={agentSession.id}
                        project={project}
                        agentRunnerHttpUrl={agentRunnerHttpUrl}
                        hookToken={hookToken}
                        projectPath={project.path}
                        onNotRunning={() => setTerminalState('not_running')}
                        onExit={() => setTerminalState('exited')}
                        onMeta={setMeta}
                    />
                )}
            </div>

            {!zoomed && <div className="ws-resize" onPointerDown={actions.resizeStart} title={cell ? `${cell.w}×${cell.h}` : undefined} />}
        </section>
    );
}

/**
 * Quadros deslizam/redimensionam pra posição nova quando o layout muda
 * (FLIP). `rects` guarda a posição de layout (sem a animação em curso) —
 * é contra ela que o arrasto decide a troca, não contra o quadro passando
 * por baixo do mouse no meio da animação.
 */
function useFlip(key) {
    const nodes = useRef(new Map());
    const rects = useRef(new Map());

    useLayoutEffect(() => {
        const next = new Map();
        nodes.current.forEach((node, id) => {
            if (!node || node.dataset.hidden !== undefined) return;
            node.getAnimations().forEach((a) => a.cancel());
            const rect = node.getBoundingClientRect();
            next.set(id, rect);
            const prev = rects.current.get(id);
            if (!prev || !rect.width || !rect.height) return;
            const dx = prev.left - rect.left;
            const dy = prev.top - rect.top;
            const sx = prev.width / rect.width;
            const sy = prev.height / rect.height;
            if (!dx && !dy && sx === 1 && sy === 1) return;
            node.animate(
                [
                    { transformOrigin: '0 0', transform: `translate(${dx}px, ${dy}px) scale(${sx}, ${sy})` },
                    { transformOrigin: '0 0', transform: 'none' },
                ],
                { duration: ANIM_MS, easing: 'cubic-bezier(.2, .8, .2, 1)' },
            );
        });
        rects.current = next;
    }, [key]);

    const refFor = (id) => {
        const ref = (node) => {
            if (node) nodes.current.set(id, node);
            else nodes.current.delete(id);
        };
        ref.current = nodes.current.get(id);
        return ref;
    };

    return { refFor, rects };
}

// Só troca quando o ponteiro entra no miolo do quadro (não na borda).
const INSET = 0.25;
function hitCenter(rects, x, y) {
    for (const [id, r] of rects) {
        const ix = r.width * INSET;
        const iy = r.height * INSET;
        if (x > r.left + ix && x < r.right - ix && y > r.top + iy && y < r.bottom - iy) return id;
    }
    return null;
}

const inside = (r, x, y) => x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;

function arrayMove(list, from, to) {
    const next = [...list];
    const [item] = next.splice(from, 1);
    next.splice(to, 0, item);
    return next;
}

/**
 * Vários terminais do Claude numa matriz que sempre preenche a tela.
 * Crescer um quadro encolhe os outros; quando nem no mínimo cabe, sai o
 * último da fila (não fixado). Tudo ao vivo durante o gesto, salvo ao
 * soltar. Encaixe em Components/workspace/gridLayout.js.
 */
export default function Workspace({ panes: serverPanes, agentRunnerWsUrl, hookToken }) {
    const { spaces: sharedSpaces = [] } = usePage().props;
    const [spaces, setSpaces] = useState(sharedSpaces);
    const [panes, setPanes] = useState(serverPanes);
    // Layout salvo: { order: [paneId], cells: { [paneId]: {x,y,w,h} } }.
    const [committed, setCommitted] = useState(null);
    // Gesto em curso: mesmo formato + removed (sai ao soltar) + ghost (espaço sendo puxado).
    const [preview, setPreview] = useState(null);
    const [drag, setDrag] = useState(null);
    const [resizingId, setResizingId] = useState(null);
    const [zoomId, setZoomId] = useState(null);
    const [focusedId, setFocusedId] = useState(null);
    const [addition, setAddition] = useState(null);
    const gridRef = useRef(null);
    const dragRects = useRef(new Map());
    const lockedUntil = useRef(0);

    useEffect(() => setSpaces(sharedSpaces), [sharedSpaces]);

    const byId = new Map(panes.map((p) => [p.id, p]));

    const cellAspect = () => {
        const r = gridRef.current?.getBoundingClientRect();
        return r && r.height ? r.width / COLS / (r.height / ROWS) : 0.6;
    };

    const toLayout = (order, result, extra = {}) => ({
        order: order.filter((id) => !result.removed.includes(id)),
        cells: Object.fromEntries(result.placed.map((c) => [c.id, { x: c.x, y: c.y, w: c.w, h: c.h }])),
        removed: result.removed,
        ...extra,
    });

    const items = (order, cells, lookup = byId, overrides = {}) =>
        order.map((id) => ({
            id,
            pinned: id !== GHOST && !!lookup.get(id)?.pinned,
            ...(cells[id] ?? DEFAULT_SIZE),
            ...overrides[id],
        }));

    function persist(next, lookup = byId, ghostProjectId = null) {
        const body = next.order.map((id) => {
            const c = next.cells[id];
            const pane = lookup.get(id);
            return {
                project_id: id === GHOST ? ghostProjectId : pane.project.id,
                x: c.x,
                y: c.y,
                w: c.w,
                h: c.h,
                pinned: id === GHOST ? false : !!pane.pinned,
            };
        });
        router.put(route('workspace.update'), { panes: body }, visit);
    }

    // Chegou layout do servidor: usa o salvo se for válido e cobrir a
    // tela; senão recalcula (ex.: quadros de antes da matriz) e salva.
    useEffect(() => {
        setPanes(serverPanes);
        const lookup = new Map(serverPanes.map((p) => [p.id, p]));
        const order = serverPanes.map((p) => p.id);
        const saved = serverPanes.map((p) => ({ id: p.id, x: p.x, y: p.y, w: p.width, h: p.height }));
        const covers = saved.reduce((n, c) => n + c.w * c.h, 0) === COLS * ROWS;

        if (saved.length === 0 || (isValidPlacement(saved) && covers)) {
            setCommitted({ order, cells: Object.fromEntries(saved.map((c) => [c.id, c])) });
            return;
        }

        const next = toLayout(order, layout(items(order, {}, lookup, Object.fromEntries(saved.map((c) => [c.id, { w: c.w, h: c.h }]))), null, { cellAspect: cellAspect() }));
        setCommitted({ order: next.order, cells: next.cells });
        persist(next, lookup);
    }, [serverPanes]);

    useEffect(() => {
        const channel = window.Echo.channel('projects');
        const onUpdated = (event) => {
            setSpaces((current) => applySessionUpdate(current, event.project_id, event.agent_session));
            setPanes((current) =>
                current.map((p) =>
                    p.project.id === event.project_id
                        ? {
                              ...p,
                              agentSession: {
                                  ...(p.agentSession?.id === event.agent_session.id ? p.agentSession : {}),
                                  id: event.agent_session.id,
                                  status: event.agent_session.status,
                                  activity: event.agent_session.activity,
                                  account: event.agent_session.account ?? null,
                              },
                          }
                        : p,
                ),
            );
        };
        channel.listen('.agent-session.updated', onUpdated);
        // Não leaveChannel: o layout escuta o mesmo canal.
        return () => channel.stopListening('.agent-session.updated', onUpdated);
    }, []);

    useEffect(() => {
        if (zoomId == null) return undefined;
        const onKey = (e) => e.key === 'Escape' && setZoomId(null);
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [zoomId]);

    const commit = (next, ghostProjectId = null) => {
        setCommitted({ order: next.order, cells: next.cells });
        setPreview(null);
        persist(next, byId, ghostProjectId);
    };

    const view = preview ?? committed ?? { order: [], cells: {} };
    const { refFor, rects } = useFlip(JSON.stringify([view.order, view.cells, zoomId]));

    // — Redimensionar: canto inferior direito, encaixa em células —
    const startResize = (e, paneId) => {
        e.preventDefault();
        e.stopPropagation();
        const node = refFor(paneId).current;
        const grid = gridRef.current;
        const start = committed?.cells[paneId];
        if (!node || !grid || !start) return;

        const gap = parseFloat(getComputedStyle(grid).columnGap) || 0;
        const rect = node.getBoundingClientRect();
        const colStep = (rect.width + gap) / start.w;
        const rowStep = (rect.height + gap) / start.h;
        const aspect = cellAspect();
        const base = committed;
        const x0 = e.clientX;
        const y0 = e.clientY;
        let lastKey = `${start.w}x${start.h}`;
        let last = null;

        e.currentTarget.setPointerCapture(e.pointerId);
        setResizingId(paneId);
        document.body.classList.add('is-resizing');

        const onMove = (ev) => {
            const w = clamp(Math.round(start.w + (ev.clientX - x0) / colStep), MIN_W, COLS);
            const h = clamp(Math.round(start.h + (ev.clientY - y0) / rowStep), MIN_H, ROWS);
            if (`${w}x${h}` === lastKey) return;
            lastKey = `${w}x${h}`;
            // Sempre a partir do layout de antes do gesto: diminuir de volta devolve o espaço.
            last = toLayout(base.order, layout(items(base.order, base.cells, byId, { [paneId]: { w, h } }), paneId, { cellAspect: aspect }));
            setPreview(last);
        };
        const onUp = () => {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onUp);
            document.body.classList.remove('is-resizing');
            setResizingId(null);
            if (last) commit(last);
            else setPreview(null);
        };
        window.addEventListener('pointermove', onMove);
        window.addEventListener('pointerup', onUp);
    };

    // — Arrastar: reordenar quadro ou puxar espaço da lista —
    const startDrag = (d) => {
        if (!committed) return;
        // Espaço que já está na grade: puxar da lista = mover o quadro dele.
        const existing = d.kind === 'project' ? panes.find((p) => p.project.id === d.id) : null;
        dragRects.current = new Map(rects.current);
        setDrag(existing ? { kind: 'pane', id: existing.id } : d);
        setPreview({ ...committed, removed: [] });
    };
    const endDrag = () => {
        setDrag(null);
        setPreview(null);
    };

    const relayout = (order, focus) =>
        toLayout(order, layout(items(order, committed.cells), focus, { cellAspect: cellAspect() }), { ghost: order.includes(GHOST) });

    const splitLayout = (target, axis, before = false) => {
        const cell = committed.cells[target];
        if (!cell) return null;
        const pair = splitPane({ ...cell, id: target }, GHOST, axis, before);
        if (!pair) return null;

        return {
            order: [...committed.order, GHOST],
            cells: { ...committed.cells, [target]: pair[0], [GHOST]: pair[1] },
            ghost: true,
            removed: [],
        };
    };

    const hover = (targetId) => {
        if (!drag || !preview || performance.now() < lockedUntil.current) return;
        const moving = drag.kind === 'pane' ? drag.id : GHOST;
        const current = preview.order;
        const to = current.indexOf(targetId);
        if (to < 0 || current[to] === moving) return;

        const from = current.indexOf(moving);
        const order = from < 0 ? [...current.slice(0, to), GHOST, ...current.slice(to)] : arrayMove(current, from, to);
        // Fixados sempre na frente da fila.
        if (pinnedFirst(order, byId).join() !== order.join()) return;

        lockedUntil.current = performance.now() + ANIM_MS;
        setPreview(relayout(order, moving));
    };

    const dragOver = (e) => {
        if (!drag) return;
        e.preventDefault();

        if (drag.kind === 'project') {
            for (const [id, rect] of dragRects.current) {
                if (!inside(rect, e.clientX, e.clientY)) continue;

                const x = (e.clientX - rect.left) / rect.width - 0.5;
                const y = (e.clientY - rect.top) / rect.height - 0.5;
                const axis = Math.abs(x) > Math.abs(y) ? 'x' : 'y';
                const other = axis === 'x' ? 'y' : 'x';
                const direction = { x, y };
                const next = splitLayout(id, axis, direction[axis] < 0) ?? splitLayout(id, other, direction[other] < 0);
                if (next) {
                    setPreview((current) => JSON.stringify(current?.cells) === JSON.stringify(next.cells) ? current : next);
                    return;
                }
                break;
            }
        }

        const target = hitCenter(rects.current, e.clientX, e.clientY);
        if (target != null && target !== GHOST) return hover(target);

        // Espaço puxado pra grade vazia (ou fora de qualquer quadro): fantasma no fim.
        if (drag.kind === 'project' && !preview?.ghost) {
            const overSomething = [...rects.current.values()].some((r) => inside(r, e.clientX, e.clientY));
            if (!overSomething) setPreview(relayout([...committed.order, GHOST], GHOST));
        }
    };

    const dragLeave = (e) => {
        // Saiu da grade de verdade (pelo ponto; relatedTarget vem null entre filhos).
        if (drag?.kind === 'project' && preview?.ghost && !inside(e.currentTarget.getBoundingClientRect(), e.clientX, e.clientY)) {
            setPreview({ ...committed, removed: [] });
        }
    };

    const drop = (e) => {
        e.preventDefault();
        if (drag && preview && JSON.stringify([preview.order, preview.cells]) !== JSON.stringify([committed.order, committed.cells])) {
            if (drag.kind === 'project') setZoomId(null);
            commit(preview, drag.kind === 'project' ? drag.id : null);
        }
        endDrag();
    };

    // — Botões —
    const add = (projectId, label) => {
        if (!committed) return;
        if (committed.order.length === 0) {
            commit(relayout([GHOST], GHOST), projectId);
            return;
        }
        setAddition({ projectId, label });
    };

    const completeAddition = (next) => {
        setZoomId(null);
        commit(next, addition.projectId);
        setAddition(null);
    };

    const splitTargets = addition ? [...committed.order].sort((a, b) => {
        const active = zoomId ?? focusedId;
        const area = (id) => committed.cells[id].w * committed.cells[id].h;
        return Number(b === active) - Number(a === active) || area(b) - area(a);
    }) : [];
    const splitOptions = [{ axis: 'x', label: 'Ao lado' }, { axis: 'y', label: 'Abaixo' }].map(({ axis, label }) => {
        const target = splitTargets.find((id) => splitPane(committed.cells[id], GHOST, axis));
        return { axis, label, target, next: target == null ? null : splitLayout(target, axis) };
    });

    const remove = (paneId) => {
        const order = committed.order.filter((id) => id !== paneId);
        const expanded = expandPanes(items(order, committed.cells));
        const covers = expanded.reduce((n, c) => n + c.w * c.h, 0) === COLS * ROWS;
        const result = covers ? { placed: expanded, removed: [] } : layout(items(order, committed.cells), null, { cellAspect: cellAspect() });
        commit(toLayout(order, result));
        if (zoomId === paneId) setZoomId(null);
    };

    const togglePin = (paneId) => {
        const nextPanes = panes.map((p) => (p.id === paneId ? { ...p, pinned: !p.pinned } : p));
        const lookup = new Map(nextPanes.map((p) => [p.id, p]));
        const order = pinnedFirst(committed.order, lookup);
        const next = { order, cells: committed.cells };
        setPanes(nextPanes);
        setCommitted({ order: next.order, cells: next.cells });
        persist(next, lookup);
    };

    const openIds = new Set(panes.map((p) => p.project.id));
    const leaving = (preview?.removed ?? []).filter((id) => id !== GHOST).map((id) => byId.get(id)).filter(Boolean);
    const agentRunnerHttpUrl = agentRunnerWsUrl.replace(/^ws/, 'http');
    // Ordem estável no DOM (por id): reordenar só muda a posição na grade,
    // não move nem remonta os terminais.
    const rendered = [...panes].sort((a, b) => a.id - b.id);
    const ghostCell = view.cells[GHOST];

    return (
        <AuthenticatedLayout>
            <Head title="Workspace" />

            {addition && (
                <Dialog title={`Adicionar ${addition.label}`} onClose={() => setAddition(null)}>
                    <div className="dialog-actions ws-split-options">
                        {splitOptions.map(({ axis, label, target, next }) => (
                            <button key={axis} type="button" className="btn btn-secondary" disabled={!next} onClick={() => completeAddition(next)}>
                                {label}{committed.order.length > 1 && next && ` de ${byId.get(target)?.project.name}`}
                            </button>
                        ))}
                        {splitOptions.every(({ next }) => !next) && (
                            <button type="button" className="btn btn-secondary" onClick={() => completeAddition(relayout([...committed.order, GHOST], GHOST))}>
                                Distribuir automaticamente
                            </button>
                        )}
                    </div>
                </Dialog>
            )}

            <div className="ws">
                <Rail spaces={spaces} openIds={openIds} onAdd={add} onDragStart={startDrag} onDragEnd={endDrag} />

                <div
                    ref={gridRef}
                    className="ws-grid"
                    style={{ gridTemplateColumns: `repeat(${COLS}, minmax(0, 1fr))`, gridTemplateRows: `repeat(${ROWS}, minmax(0, 1fr))` }}
                    onDragOver={dragOver}
                    onDragLeave={dragLeave}
                    onDrop={drop}
                >
                    {panes.length === 0 && !ghostCell && <div className="empty ws-empty">Arraste um espaço pra cá</div>}

                    {rendered.map((pane) => {
                        const cell = view.cells[pane.id];
                        const zoomed = zoomId === pane.id;

                        return (
                            <Pane
                                key={pane.id}
                                pane={pane}
                                cell={cell}
                                hidden={!cell || (zoomId != null && !zoomed)}
                                zoomed={zoomed}
                                resizing={resizingId === pane.id}
                                dragging={drag?.kind === 'pane' && drag.id === pane.id}
                                focused={focusedId === pane.id}
                                nodeRef={refFor(pane.id)}
                                wsBase={agentRunnerWsUrl}
                                hookToken={hookToken}
                                agentRunnerHttpUrl={agentRunnerHttpUrl}
                                actions={{
                                    focus: () => setFocusedId(pane.id),
                                    dragStart: () => startDrag({ kind: 'pane', id: pane.id }),
                                    dragEnd: endDrag,
                                    zoom: () => setZoomId((z) => (z === pane.id ? null : pane.id)),
                                    togglePin: () => togglePin(pane.id),
                                    remove: () => remove(pane.id),
                                    resizeStart: (e) => startResize(e, pane.id),
                                }}
                            />
                        );
                    })}

                    {ghostCell && (
                        <div
                            ref={refFor(GHOST)}
                            className="ws-ghost"
                            style={{ gridColumn: `${ghostCell.x + 1} / span ${ghostCell.w}`, gridRow: `${ghostCell.y + 1} / span ${ghostCell.h}` }}
                        />
                    )}

                    {leaving.length > 0 && (
                        <div className="ws-leaving">
                            Sai: {leaving.map((p) => `${p.project.name}${p.project.label === 'principal' ? '' : ` · ${p.project.label}`}`).join(', ')}
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
