// Canal WhatsApp do assistente: QR, número conectado e o interruptor da
// conversa. Aparece em Configurações (WhatsAppSection) e como atalho no
// cabeçalho do painel do assistente. Tudo passa pelo
// AssistantWhatsAppController, que repassa ao bridge (whatsapp/).
import { getJson, xsrfHeader } from '@/lib/http';
import { useCallback, useEffect, useState } from 'react';

const POLL_MS = 2000;

const STATE_LABEL = {
    disconnected: 'Desconectado',
    connecting: 'Conectando…',
    qr: 'Aguardando a leitura do QR',
    connected: 'Conectado',
};

/** Status do bridge; com `poll`, atualiza a cada 2 s (QR muda, conexão sobe). */
export function useWhatsApp({ poll }) {
    const [status, setStatus] = useState(null);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(false);

    const refresh = useCallback(() => getJson(route('assistant.whatsapp')).then(setStatus).catch(() => setStatus({ state: 'unavailable' })), []);

    useEffect(() => {
        refresh();
        if (!poll) return undefined;
        const timer = window.setInterval(refresh, POLL_MS);
        return () => window.clearInterval(timer);
    }, [poll, refresh]);

    const run = async (name, body) => {
        setBusy(true);
        setError(null);
        try {
            await getJson(route(name), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
                body: body ? JSON.stringify(body) : undefined,
            });
            await refresh();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    };

    return { status, error, busy, run };
}

/** Estado, QR, interruptor e botões. `buttonClass`: o do dock ou o das Configurações. */
export function WhatsAppBody({ status, error, busy, run, buttonClass }) {
    const connected = status.state === 'connected';

    return (
        <>
            <p className="assistant-wa-state">
                {STATE_LABEL[status.state] ?? status.state}
                {connected && status.number && <> como <b>+{status.number}</b></>}
            </p>

            {status.state === 'qr' && status.qr && (
                <>
                    <img className="assistant-wa-qr" src={status.qr} alt="QR code do WhatsApp" width={200} height={200} />
                    <p className="assistant-wa-hint">No celular: WhatsApp → Aparelhos conectados → Conectar um aparelho.</p>
                </>
            )}

            {connected && (
                <label className="assistant-wa-switch">
                    <input type="checkbox" checked={Boolean(status.active)} disabled={busy} onChange={(e) => run('assistant.whatsapp.conversation', { active: e.target.checked })} />
                    Conversar pelo WhatsApp
                </label>
            )}

            {error && <p className="assistant-error">{error}</p>}

            <div className="assistant-wa-actions">
                {status.state === 'disconnected' && (
                    <button type="button" className={buttonClass} disabled={busy} onClick={() => run('assistant.whatsapp.connect')}>
                        Conectar
                    </button>
                )}
                {status.state !== 'disconnected' && (
                    <button type="button" className={buttonClass} disabled={busy} onClick={() => run('assistant.whatsapp.logout')}>
                        Desconectar
                    </button>
                )}
            </div>
        </>
    );
}

/** Atalho no cabeçalho do painel do assistente; some sem o container. */
export default function WhatsAppControl() {
    const [open, setOpen] = useState(false);
    const whatsapp = useWhatsApp({ poll: open });
    const { status } = whatsapp;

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
                    <WhatsAppBody {...whatsapp} buttonClass="assistant-head-btn" />
                </div>
            )}
        </span>
    );
}
