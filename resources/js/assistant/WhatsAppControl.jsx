// Canal WhatsApp do assistente: conexão por QR, interruptor da conversa e
// como usar. A tela completa fica em Configurações (WhatsAppSetup); o
// cabeçalho do painel do assistente tem um atalho compacto. Tudo passa
// pelo AssistantWhatsAppController, que repassa ao bridge (whatsapp/).
import { CheckIcon } from '@/Components/ui/icons';
import { getJson, xsrfHeader } from '@/lib/http';
import { useCallback, useEffect, useRef, useState } from 'react';

const POLL_MS = 2000;

const STATE = {
    unavailable: { label: 'Fora do ar', dot: 'stopped' },
    disconnected: { label: 'Desconectado', dot: 'stopped' },
    connecting: { label: 'Conectando…', dot: 'needs_input' },
    qr: { label: 'Aguardando o QR', dot: 'needs_input' },
    connected: { label: 'Conectado', dot: 'running' },
};

/** 5511999990000 → +55 (11) 99999-0000; outros países como vieram. */
export function formatPhone(number) {
    const br = /^55(\d{2})(\d{4,5})(\d{4})$/.exec(number ?? '');
    return br ? `+55 (${br[1]}) ${br[2]}-${br[3]}` : number ? `+${number}` : '';
}

/** Status do bridge; com `poll`, atualiza a cada 2 s (QR muda, conexão sobe). */
export function useWhatsApp({ poll }) {
    const [status, setStatus] = useState(null);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(null); // nome da ação em andamento
    const [qrExpired, setQrExpired] = useState(false);
    const previous = useRef(null);

    const refresh = useCallback(
        () =>
            getJson(route('assistant.whatsapp'))
                .catch(() => ({ state: 'unavailable' }))
                .then((next) => {
                    // QR esgotou sozinho: estava mostrando o QR e voltou pra desconectado.
                    if (previous.current === 'qr' && next.state === 'disconnected') setQrExpired(true);
                    if (next.state !== 'disconnected') setQrExpired(false);
                    previous.current = next.state;
                    setStatus(next);
                }),
        [],
    );

    useEffect(() => {
        refresh();
        if (!poll) return undefined;
        const timer = window.setInterval(refresh, POLL_MS);
        return () => window.clearInterval(timer);
    }, [poll, refresh]);

    const run = async (name, body) => {
        setBusy(name);
        setError(null);
        try {
            await getJson(route(name), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
                body: body ? JSON.stringify(body) : undefined,
            });
            if (name === 'assistant.whatsapp.logout') previous.current = 'disconnected';
            await refresh();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(null);
        }
    };

    const connect = () => run('assistant.whatsapp.connect');
    const disconnect = () => {
        if (window.confirm('Desconectar o WhatsApp? O login sai deste Cockpit, e pra voltar é preciso ler o QR de novo.')) {
            run('assistant.whatsapp.logout');
        }
    };
    const setActive = (active) => run('assistant.whatsapp.conversation', { active });
    const setNotices = (on) => run('assistant.whatsapp.notices', { on });

    return { status, error, busy, qrExpired, connect, disconnect, setActive, setNotices };
}

export function WhatsAppStatus({ status }) {
    const state = STATE[status.state] ?? { label: status.state, dot: 'stopped' };
    return (
        <span className="wa-status">
            <span className="status-dot" data-status={state.dot} />
            {state.label}
            {status.state === 'connected' && status.number && <b>{formatPhone(status.number)}</b>}
        </span>
    );
}

function Switch({ checked, disabled, onChange, label }) {
    return (
        <label className="wa-switch" data-disabled={disabled ? '' : undefined}>
            <input type="checkbox" role="switch" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
            <span className="wa-switch-track" aria-hidden="true" />
            <span>{label}</span>
        </label>
    );
}

export function CopyChip({ text }) {
    const [copied, setCopied] = useState(false);
    const copy = () =>
        navigator.clipboard?.writeText(text).then(() => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1500);
        });
    return (
        <button type="button" className="wa-chip" onClick={copy} title="Copiar">
            <code>{text}</code>
            <span className="wa-chip-hint">{copied ? 'copiado' : 'copiar'}</span>
        </button>
    );
}

function QrBlock({ status, qrExpired, busy, connect, buttonClass }) {
    if (status.state === 'qr' && status.qr) {
        return (
            <div className="wa-qr-row">
                <img className="wa-qr" src={status.qr} alt="QR code do WhatsApp" width={176} height={176} />
                <ol className="wa-qr-steps">
                    <li>Abra o WhatsApp no celular.</li>
                    <li>
                        Toque em <b>Aparelhos conectados</b> → <b>Conectar um aparelho</b>.
                    </li>
                    <li>Aponte a câmera para este QR.</li>
                </ol>
            </div>
        );
    }
    if (status.state === 'connecting') return <p className="wa-muted">Conectando ao WhatsApp…</p>;
    return (
        <div className="wa-row">
            {qrExpired && <span className="wa-muted">O QR expirou.</span>}
            <button type="button" className={buttonClass} disabled={busy !== null} onClick={connect}>
                {busy === 'assistant.whatsapp.connect' ? 'Gerando o QR…' : qrExpired ? 'Gerar outro QR' : 'Conectar'}
            </button>
        </div>
    );
}

function Step({ n, done, title, children }) {
    return (
        <li className="wa-step" data-done={done ? '' : undefined}>
            <span className="step-badge">{done ? <CheckIcon size={11} /> : n}</span>
            <div className="wa-step-body">
                <strong>{title}</strong>
                {children}
            </div>
        </li>
    );
}

/** Mensagens do próprio celular que o Cockpit não conseguiu ler (sessão de criptografia). */
function DecryptWarning({ status }) {
    if (!status.decryptFailures) return null;
    return (
        <p className="callout callout-danger" style={{ margin: 0, fontSize: '12.5px' }}>
            {status.decryptFailures === 1 ? 'Uma mensagem' : `${status.decryptFailures} mensagens`} do seu celular não {status.decryptFailures === 1 ? 'pôde' : 'puderam'} ser
            lida{status.decryptFailures === 1 ? '' : 's'} nos últimos minutos. Mande de novo; se continuar, desconecte e leia o QR de novo.
        </p>
    );
}

/** Tela completa, em Configurações. */
export function WhatsAppSetup({ whatsapp }) {
    const { status, error, busy, qrExpired, connect, disconnect, setActive, setNotices } = whatsapp;
    const connected = status.state === 'connected';
    const active = connected && Boolean(status.active);
    const notices = status.notices !== false;

    return (
        <>
            <DecryptWarning status={status} />
            <ol className="wa-steps">
                <Step n={1} done={connected} title="Conectar o seu número">
                    {connected ? (
                        <p className="wa-muted">Pronto. Só o chat com você mesmo é lido.</p>
                    ) : (
                        <QrBlock status={status} qrExpired={qrExpired} busy={busy} connect={connect} buttonClass="btn btn-primary btn-sm" />
                    )}
                </Step>

                <Step n={2} done={active} title="Ligar a conversa">
                    <Switch
                        checked={active}
                        disabled={!connected || busy !== null}
                        onChange={setActive}
                        label={active ? 'Ligada' : connected ? 'Desligada' : 'Conecte o número primeiro'}
                    />
                    <p className="wa-muted">
                        {active
                            ? 'O que você mandar em "Mensagem para mim" vai para o assistente.'
                            : 'Desligada, o chat com você mesmo continua só seu.'}
                    </p>
                    <Switch
                        checked={active && notices}
                        disabled={!active || busy !== null}
                        onChange={setNotices}
                        label="Avisos dos projetos"
                    />
                    <p className="wa-muted">
                        {active && notices
                            ? 'Quando um projeto termina ou precisa de você, o aviso também chega no WhatsApp.'
                            : 'Os avisos dos projetos ficam só no Cockpit.'}
                    </p>
                </Step>

                <Step n={3} done={false} title="Conversar">
                    <p className="wa-muted">
                        No celular, abra o chat com você mesmo e escreva, ou mande uma nota de voz. A resposta chega com <code>*Cockpit:*</code> na frente,
                        e a de uma nota de voz começa com <code>Ouvi: "…"</code>, o que foi entendido. O que você escreve no chat do Cockpit é respondido
                        só no Cockpit.
                    </p>
                    <p className="wa-muted">
                        Também dá para pedir ao assistente: "desliga os avisos do WhatsApp" ou "para de me mandar no WhatsApp".
                    </p>
                    <div className="wa-row">
                        <span className="wa-muted">Pelo próprio chat:</span>
                        <CopyChip text="/cockpit-start" />
                        <CopyChip text="/cockpit-stop" />
                    </div>
                </Step>
            </ol>

            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}

            <footer className="wa-footer">
                <span className="wa-muted">API não oficial do WhatsApp: o número pode ser bloqueado.</span>
                {status.state !== 'disconnected' && (
                    <button type="button" className="btn btn-danger btn-sm" disabled={busy !== null} onClick={disconnect}>
                        Desconectar
                    </button>
                )}
            </footer>
        </>
    );
}

/** Atalho no cabeçalho do painel do assistente; some sem o container. */
export default function WhatsAppControl() {
    const [open, setOpen] = useState(false);
    const whatsapp = useWhatsApp({ poll: open });
    const { status, busy, error, qrExpired, connect, setActive } = whatsapp;

    if (!status || status.state === 'unavailable') return null;

    const connected = status.state === 'connected';

    return (
        <span className="assistant-wa">
            <button
                type="button"
                className="assistant-head-btn"
                data-on={connected && status.active ? '' : undefined}
                onClick={() => setOpen((o) => !o)}
                title={connected ? `WhatsApp ${status.active ? 'com a conversa ligada' : 'conectado, conversa desligada'}` : 'Conectar o WhatsApp'}
            >
                WhatsApp
            </button>
            {open && (
                <div className="assistant-wa-pop" role="dialog" aria-label="WhatsApp">
                    <WhatsAppStatus status={status} />
                    <DecryptWarning status={status} />
                    {connected ? (
                        <Switch checked={Boolean(status.active)} disabled={busy !== null} onChange={setActive} label="Conversar pelo WhatsApp" />
                    ) : (
                        <QrBlock status={status} qrExpired={qrExpired} busy={busy} connect={connect} buttonClass="assistant-head-btn" />
                    )}
                    {error && <p className="assistant-error">{error}</p>}
                    <a className="wa-muted" href={route('settings.index')}>
                        Mais em Configurações
                    </a>
                </div>
            )}
        </span>
    );
}
