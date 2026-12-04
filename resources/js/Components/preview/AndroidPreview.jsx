import Spinner from '@/Components/Spinner';
import { xsrfHeader } from '@/lib/http';
import * as Popover from '@radix-ui/react-popover';
import { useEffect, useRef, useState } from 'react';

// Serial do emulador dentro do container (porta de console 5554) e porta
// interna do scrcpy-server que o ws-scrcpy usa.
const SERIAL = 'emulator-5554';

/** Página do ws-scrcpy já no stream do emulador, sem a lista de aparelhos. */
export function streamUrl(host) {
    const ws = `ws://${host}/?action=proxy-adb&remote=${encodeURIComponent('tcp:8886')}&udid=${SERIAL}`;
    return `http://${host}/#!action=stream&udid=${SERIAL}&player=mse&ws=${encodeURIComponent(ws)}`;
}

async function command(project, action) {
    const response = await fetch(route('projects.android', { project: project.id, action }), {
        method: 'POST',
        headers: { Accept: 'application/json', ...xsrfHeader() },
    });
    const json = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(json.message ?? json.output ?? `HTTP ${response.status}`);
    return json;
}

// Borda da .frame-box, somada à largura do vídeo. A barra de botões do
// ws-scrcpy fica escondida na imagem (docker/android/emulator): a do
// aparelho é a do Cockpit, aqui em cima.
const FRAME_BORDER = 2;

/**
 * Emulador deste projeto: API + tela (largura × altura px, dpi). Projeto
 * Android começa sem emulador: salvar aqui cria; mudar depois recria.
 */
function DeviceForm({ project, current, onSaved, onCancel }) {
    const [form, setForm] = useState({
        api: current?.api ?? project.android_suggested_api,
        width: current?.width ?? '', height: current?.height ?? '', density: current?.density ?? '',
    });
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    async function submit(e) {
        e.preventDefault();
        setBusy(true);
        setError(null);
        try {
            const response = await fetch(route('projects.android.device', project.id), {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ api: Number(form.api), width: Number(form.width), height: Number(form.height), density: Number(form.density) }),
            });
            const json = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(json.message ?? `HTTP ${response.status}`);
            onSaved(json.device);
        } catch (err) {
            setError(err.message);
        } finally {
            setBusy(false);
        }
    }

    const size = { width: current ? '66px' : '90px' };
    const field = (key, placeholder) => (
        <input className="input mono" type="number" required placeholder={placeholder} title={placeholder} value={form[key]} style={size}
            onChange={(e) => setForm({ ...form, [key]: e.target.value })} />
    );
    const filled = form.width && form.height && form.density;

    return (
        <form onSubmit={submit} style={{ display: 'flex', flexDirection: 'column', gap: '10px', alignItems: current ? 'stretch' : 'center' }}>
            {!current && <b style={{ fontSize: '13px' }}>Emulador</b>}
            <select className="input" title="Versão do Android" value={form.api} onChange={(e) => setForm({ ...form, api: e.target.value })} style={{ width: current ? '100%' : 'auto' }}>
                {Object.entries(project.android_apis ?? {}).sort(([a], [b]) => b - a).map(([api, name]) => (
                    <option key={api} value={api}>API {api} · {name}</option>
                ))}
            </select>
            <span className="row" style={{ gap: '4px', alignItems: 'center' }}>
                {field('width', 'largura')}×{field('height', 'altura')}{field('density', 'dpi')}
            </span>
            <span className="row" style={{ gap: '4px', justifyContent: current ? 'flex-end' : 'center' }}>
                {onCancel && <button type="button" className="btn btn-ghost btn-ghost-muted btn-sm" onClick={onCancel} disabled={busy}>Voltar</button>}
                <button type="submit" className="btn btn-secondary btn-sm" disabled={busy || !filled}>
                    {busy ? <><Spinner /> {current ? 'Recriando…' : 'Criando…'}</> : current ? 'Recriar emulador' : 'Criar emulador'}
                </button>
            </span>
            {busy && <span className="muted" style={{ fontSize: '12px' }}>API nova baixa ~1 GB na 1ª vez.</span>}
            {error && <span style={{ fontSize: '12px', color: '#e0a86a', whiteSpace: 'pre-wrap' }}>{error}</span>}
        </form>
    );
}

const DOTS = <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="12" cy="5" r="1.8" /><circle cx="12" cy="12" r="1.8" /><circle cx="12" cy="19" r="1.8" /></svg>;

/** ⋮ do preview: emulador (ver/recriar) e abrir a tela em outra aba. */
function EmulatorMenu({ project, device, onSaved }) {
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState(false);

    return (
        <Popover.Root open={open} onOpenChange={(next) => { setOpen(next); if (!next) setEditing(false); }}>
            <Popover.Trigger asChild>
                <button type="button" className="btn btn-ghost btn-ghost-muted btn-xs" title="Emulador" aria-label="Emulador">{DOTS}</button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="end" sideOffset={6} collisionPadding={12} className="flyout menu" style={{ width: '260px' }}>
                    <div className="menu-head">
                        <div className="menu-head-text">
                            <span className="menu-head-name">Emulador</span>
                            <span className="menu-head-sub mono">{device ? `API ${device.api} · ${device.width}×${device.height} · ${device.density}dpi` : 'não criado'}</span>
                        </div>
                    </div>
                    {editing ? (
                        <div style={{ padding: '4px 6px 6px' }}>
                            <DeviceForm project={project} current={device} onCancel={() => setEditing(false)}
                                onSaved={(next) => { setOpen(false); setEditing(false); onSaved(next); }} />
                        </div>
                    ) : (
                        <>
                            {device && <button type="button" className="menu-item" onClick={() => setEditing(true)}>Alterar emulador…</button>}
                            <a className="menu-item" href={streamUrl(project.preview_host)} target="_blank" rel="noreferrer" onClick={() => setOpen(false)}>Abrir tela em nova aba ↗</a>
                        </>
                    )}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

const KEYS = [
    ['back', '◁', 'Voltar'],
    ['home', '○', 'Home'],
    ['apps', '▢', 'Apps recentes'],
    ['rotate', '⟲', 'Girar'],
];

/**
 * Preview de projeto Android nativo: a tela do emulador (ws-scrcpy) com
 * os botões do aparelho e "Rodar" (build + instala + abre). Sem abas de
 * sessão nem barra de URL — é um aparelho só. Ver AndroidStack.
 */
export default function AndroidPreview({ project, actions, running, onFitWidth }) {
    const [booted, setBooted] = useState(null);
    const [device, setDevice] = useState(project.android_device);
    // Muda a cada troca de aparelho: o emulador foi recriado, volta a esperar o boot.
    const [bootRun, setBootRun] = useState(0);
    const [crashed, setCrashed] = useState(false);
    const [busy, setBusy] = useState(null);
    const [message, setMessage] = useState(null);
    const [frameKey, setFrameKey] = useState(0);
    const [screen, setScreen] = useState(null);
    const [frameHeight, setFrameHeight] = useState(0);
    const frameBox = useRef(null);

    // Largura do painel = vídeo na altura disponível (proporção da tela do
    // aparelho, já girada) + controles do ws-scrcpy: sem faixa vazia do lado.
    useEffect(() => {
        const el = frameBox.current;
        if (!el) return undefined;
        const observer = new ResizeObserver(([entry]) => setFrameHeight(Math.round(entry.contentRect.height)));
        observer.observe(el);
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        if (!onFitWidth || !screen?.width || !screen?.height || frameHeight < 100) return;
        onFitWidth(Math.round((frameHeight * screen.width) / screen.height) + FRAME_BORDER);
    }, [screen?.width, screen?.height, frameHeight]);

    // Até o Android bootar o ws-scrcpy não acha o aparelho: espera e recarrega.
    useEffect(() => {
        if (!running || !device) {
            setBooted(null);
            return undefined;
        }
        let stop = false;
        const poll = async () => {
            const status = await command(project, 'status').catch(() => ({ running: true, booted: false }));
            if (stop) return;
            const ok = Boolean(status.booted);
            setCrashed(status.running === false);
            if (status.screen) setScreen(status.screen);
            setBooted((was) => {
                if (ok && was === false) setFrameKey((k) => k + 1);
                return ok;
            });
            if (!ok) setTimeout(poll, status.running === false ? 10000 : 3000);
        };
        poll();
        return () => { stop = true; };
    }, [project.id, running, bootRun]);

    async function run(action) {
        setBusy(action);
        setMessage(null);
        try {
            const result = await command(project, action);
            if (action === 'run') setMessage({ ok: true, text: 'App atualizado.' });
            // Girou: a proporção mudou, o painel acompanha.
            if (action === 'rotate') {
                const status = await command(project, 'status').catch(() => null);
                if (status?.screen) setScreen(status.screen);
            }
            return result;
        } catch (e) {
            setMessage({ ok: false, text: e.message });
        } finally {
            setBusy(null);
        }
    }

    const ready = running && device && booted;

    function created(next) {
        setDevice(next);
        setScreen({ width: next.width, height: next.height });
        setBooted(false);
        setBootRun((n) => n + 1);
    }

    return (
        <>
            {/* Uma linha só: teclas do aparelho · status · Rodar app · ⋮ · parar (igual ao web, no canto). */}
            <div className="preview-bar">
                {KEYS.map(([action, icon, title]) => (
                    <button key={action} type="button" className="btn btn-ghost btn-ghost-muted btn-xs" disabled={!ready || busy !== null} onClick={() => run(action)} title={title}>{icon}</button>
                ))}
                <button type="button" className="btn btn-ghost btn-ghost-muted btn-xs" disabled={!ready || busy !== null} onClick={() => run('restart')} title="Reabrir o app">⟳</button>
                <span className="muted" style={{ flex: 1, fontSize: '12px', marginLeft: '8px', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                    {ready ? null : !device ? 'Sem emulador' : !running ? 'Parado' : crashed ? 'Emulador caiu' : booted === null ? 'Conectando…' : <><Spinner /> Iniciando…</>}
                </span>
                <button type="button" className="btn btn-secondary btn-xs" disabled={!ready || busy !== null} onClick={() => run('run')} title="Compila, instala e abre o app no emulador">
                    {busy === 'run' ? <><Spinner /> Rodando…</> : 'Rodar app'}
                </button>
                <EmulatorMenu project={project} device={device} onSaved={created} />
                {actions}
            </div>

            {message && <p style={{ margin: '0 0 8px', fontSize: '12px', color: message.ok ? undefined : '#e0a86a', whiteSpace: 'pre-wrap', maxHeight: '120px', overflow: 'auto' }}>{message.text}</p>}

            <div ref={frameBox} className="frame-box" style={{ background: '#000' }}>
                {ready ? (
                    <iframe
                        key={frameKey}
                        src={streamUrl(project.preview_host)}
                        allow="clipboard-read; clipboard-write; fullscreen"
                        title={`Emulador Android — ${project.name}`}
                        style={{ width: '100%', height: '100%', border: 'none', background: '#000' }}
                    />
                ) : (
                    <div className="row muted" style={{ height: '100%', justifyContent: 'center', fontSize: '13px', padding: '16px' }}>
                        {!device ? <DeviceForm project={project} onSaved={created} />
                            : !running ? 'Inicie o projeto pra ligar o emulador.'
                            : crashed ? 'O emulador parou — veja os logs do serviço emulator.'
                            : <><Spinner /> O emulador leva até um minuto pra iniciar.</>}
                    </div>
                )}
            </div>
        </>
    );
}
