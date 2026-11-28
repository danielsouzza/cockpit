import Spinner from '@/Components/Spinner';
import { SearchIcon } from '@/Components/ui/icons';
import { getJson } from '@/lib/http';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

// Cores ANSI básicas (30–37 / 90–97) → classe; o resto é ignorado.
const ANSI_COLORS = { 30: 'k', 31: 'r', 32: 'g', 33: 'y', 34: 'b', 35: 'm', 36: 'c', 37: 'w', 90: 'k', 91: 'r', 92: 'g', 93: 'y', 94: 'b', 95: 'm', 96: 'c', 97: 'w' };
const ERROR_RE = /\b(error|exception|fatal|failed|critical|panic|uncaught|traceback|stack trace|sqlstate)\b|\bERR\b|\s5\d\d\s/i;
const WARN_RE = /\b(warn(ing)?|deprecated)\b|\bWRN\b/i;

function ansiSpans(line) {
    const out = [];
    let color = null;
    let bold = false;
    let last = 0;
    const re = /\x1b\[([\d;]*)m/g;
    let m;
    while ((m = re.exec(line))) {
        if (m.index > last) out.push({ text: line.slice(last, m.index), color, bold });
        for (const code of (m[1] || '0').split(';').map(Number)) {
            if (code === 0) { color = null; bold = false; } else if (code === 1) bold = true;
            else if (code === 22) bold = false;
            else if (code === 39) color = null;
            else if (ANSI_COLORS[code]) color = ANSI_COLORS[code];
        }
        last = re.lastIndex;
    }
    if (last < line.length) out.push({ text: line.slice(last), color, bold });
    return out;
}

const strip = (s) => s.replace(/\x1b\[[\d;]*[A-Za-z]/g, '');

const TAILS = [200, 500, 2000];

/**
 * Logs dos containers do espaço sem abrir terminal/IDE: escolhe o
 * serviço (um compose pode ter vários — backend, frontend, banco…),
 * acompanha ao vivo (poll de 2s com a aba visível), filtra, destaca
 * erro/aviso e copia o que está na tela.
 */
export default function ContainerLogs({ project }) {
    const [containers, setContainers] = useState(null);
    const [service, setService] = useState(null);
    const [log, setLog] = useState('');
    const [error, setError] = useState(null);
    const [loading, setLoading] = useState(false);
    const [follow, setFollow] = useState(true);
    const [tail, setTail] = useState(500);
    const [filter, setFilter] = useState('');
    const [onlyErrors, setOnlyErrors] = useState(false);
    const [copied, setCopied] = useState(false);
    const bodyRef = useRef(null);
    const stickRef = useRef(true);

    const loadContainers = useCallback(() => {
        getJson(route('projects.docker.containers', project.id))
            .then((json) => {
                const list = json.containers ?? [];
                setContainers(list);
                setService((current) => {
                    if (current && list.some((c) => c.service === current)) return current;
                    const running = list.filter((c) => c.state === 'running');
                    const preferred = ['app', 'laravel.test', 'backend', 'web', 'frontend', 'api'];
                    return (preferred.map((p) => running.find((c) => c.service === p)).find(Boolean) ?? running[0] ?? list[0])?.service ?? null;
                });
            })
            .catch(() => setContainers([]));
    }, [project.id]);

    // Uma requisição por vez (docker no WSL pode levar segundos) e
    // resposta de outro serviço/tail é descartada.
    const inFlight = useRef(null);
    const loadLog = useCallback((showSpinner = false) => {
        if (!service) return;
        if (inFlight.current && !showSpinner) return;
        inFlight.current?.abort();
        const controller = new AbortController();
        inFlight.current = controller;
        if (showSpinner) setLoading(true);
        getJson(route('projects.docker.logs', { project: project.id, service, tail }), { signal: controller.signal })
            .then((json) => {
                // Mesmo texto: não re-renderiza 2000 linhas à toa.
                setLog((current) => (current === (json.log ?? '') ? current : json.log ?? ''));
                setError(null);
            })
            .catch((e) => e.name !== 'AbortError' && setError(e.message))
            .finally(() => {
                if (inFlight.current !== controller) return;
                inFlight.current = null;
                setLoading(false);
            });
    }, [project.id, service, tail]);

    useEffect(() => () => inFlight.current?.abort(), [loadLog]);

    useEffect(() => {
        loadContainers();
        const timer = setInterval(() => !document.hidden && loadContainers(), 10000);
        return () => clearInterval(timer);
    }, [loadContainers]);

    useEffect(() => {
        stickRef.current = true;
        loadLog(true);
        if (!follow) return undefined;
        const timer = setInterval(() => !document.hidden && loadLog(), 2000);
        return () => clearInterval(timer);
    }, [loadLog, follow]);

    // Parse (ANSI, nível) só quando o log muda; filtro só filtra.
    const parsed = useMemo(() => log.replace(/\n$/, '').split('\n').map((raw, i) => {
        const plain = strip(raw);
        return { n: i + 1, plain, spans: ansiSpans(raw), level: ERROR_RE.test(plain) ? 'error' : WARN_RE.test(plain) ? 'warn' : null };
    }), [log]);
    const errorCount = useMemo(() => parsed.filter((l) => l.level === 'error').length, [parsed]);
    const lines = useMemo(() => {
        const f = filter.trim().toLowerCase();
        return parsed.filter((l) => (!f || l.plain.toLowerCase().includes(f)) && (!onlyErrors || l.level === 'error'));
    }, [parsed, filter, onlyErrors]);

    // Rola pro fim só se o usuário já estava no fim (lendo algo acima, não puxa).
    useEffect(() => {
        const el = bodyRef.current;
        if (el && stickRef.current) el.scrollTop = el.scrollHeight;
    }, [lines]);

    const onScroll = () => {
        const el = bodyRef.current;
        stickRef.current = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
    };

    const copy = () => {
        navigator.clipboard?.writeText(lines.map((l) => l.plain).join('\n')).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        }).catch(() => {});
    };

    if (containers === null) {
        return <div className="empty" style={{ flex: 1, justifyContent: 'center' }}><Spinner /></div>;
    }
    if (containers.length === 0) {
        return (
            <div className="empty" style={{ flex: 1, justifyContent: 'center' }}>
                <span>Nenhum container deste espaço. Suba com “Iniciar” na barra de cima.</span>
            </div>
        );
    }

    const current = containers.find((c) => c.service === service);

    return (
        <div className="logs">
            <div className="logs-services" role="tablist" aria-label="Containers">
                {containers.map((c) => (
                    <button
                        key={c.service}
                        type="button"
                        role="tab"
                        className="logs-service"
                        data-active={c.service === service}
                        aria-selected={c.service === service}
                        title={`${c.name} — ${c.status}`}
                        onClick={() => { setService(c.service); setLog(''); }}
                    >
                        <span className="status-dot" data-status={c.state === 'running' ? 'running' : 'idle'} />
                        {c.service}
                    </button>
                ))}
            </div>

            <div className="logs-toolbar">
                <div className="logs-filter">
                    <SearchIcon size={12} />
                    <input placeholder="Filtrar linhas…" value={filter} onChange={(e) => setFilter(e.target.value)} />
                </div>
                <button type="button" className="logs-chip" data-active={onlyErrors} onClick={() => setOnlyErrors((v) => !v)} title="Mostrar só linhas com erro/exceção">
                    Erros{errorCount > 0 && <span className="logs-count">{errorCount}</span>}
                </button>
                <button type="button" className="logs-chip" data-active={follow} onClick={() => setFollow((v) => !v)} title="Atualiza a cada 2s">
                    <span className="status-dot" data-status={follow ? 'running' : 'idle'} /> Ao vivo
                </button>
                <select className="logs-select" value={tail} onChange={(e) => setTail(Number(e.target.value))} title="Quantas linhas buscar">
                    {TAILS.map((t) => <option key={t} value={t}>últimas {t}</option>)}
                </select>
                <button type="button" className="btn btn-ghost btn-xs" onClick={() => loadLog(true)} title="Atualizar agora" disabled={loading}>
                    {loading ? <Spinner /> : '↻'}
                </button>
                <button type="button" className="btn btn-ghost btn-xs" onClick={copy} title="Copiar as linhas visíveis">
                    {copied ? 'Copiado ✓' : 'Copiar'}
                </button>
            </div>

            <div className="logs-body" ref={bodyRef} onScroll={onScroll}>
                {error && <div className="logs-line" data-level="error">{error}</div>}
                {!error && lines.length === 0 && (
                    <div className="logs-empty">{log ? 'Nada com esse filtro.' : current?.state === 'running' ? 'Sem saída ainda.' : `Container ${current?.status?.toLowerCase() ?? 'parado'}.`}</div>
                )}
                {lines.map((l) => (
                    <div key={l.n} className="logs-line" data-level={l.level ?? undefined}>
                        <span className="logs-n">{l.n}</span>
                        <span className="logs-text">
                            {l.spans.map((s, i) => (
                                <span key={i} className={s.color ? `ansi-${s.color}` : undefined} style={s.bold ? { fontWeight: 600 } : undefined}>{s.text}</span>
                            ))}
                        </span>
                    </div>
                ))}
            </div>

            <div className="logs-foot">
                <span className="mono">{current?.name}</span>
                <span>{current?.status}</span>
            </div>
        </div>
    );
}
