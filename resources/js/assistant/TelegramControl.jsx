// Canal Telegram do assistente: token do @BotFather, pareamento pelo link
// e interruptores. A tela completa fica em Configurações (TelegramSetup);
// o cabeçalho do painel do assistente tem um atalho compacto. Tudo passa
// pelo AssistantTelegramController.
import { getJson, xsrfHeader } from '@/lib/http';
import { useCallback, useEffect, useState } from 'react';
import { Step, Switch } from './channelUi';

const POLL_MS = 3000;

const STATE = {
    unconfigured: { label: 'Sem bot', dot: 'stopped' },
    unpaired: { label: 'Aguardando pareamento', dot: 'needs_input' },
    paired: { label: 'Conectado', dot: 'running' },
};

/** Status do bot; com `poll`, atualiza sozinho (o pareamento acontece no celular). */
export function useTelegram({ poll }) {
    const [status, setStatus] = useState(null);
    const [error, setError] = useState(null);
    const [busy, setBusy] = useState(null);

    const refresh = useCallback(
        () =>
            getJson(route('assistant.telegram'))
                .then(setStatus)
                .catch((e) => setError(e.message)),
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
            setStatus(
                await getJson(route(name), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
                    body: body ? JSON.stringify(body) : undefined,
                }),
            );
            return true;
        } catch (e) {
            setError(e.message);
            return false;
        } finally {
            setBusy(null);
        }
    };

    return {
        status,
        error,
        busy,
        connect: (token) => run('assistant.telegram.connect', { token }),
        setConversation: (active) => run('assistant.telegram.conversation', { active }),
        setNotices: (on) => run('assistant.telegram.notices', { on }),
        disconnect: () => {
            if (window.confirm('Desconectar o bot do Telegram?')) run('assistant.telegram.disconnect');
        },
    };
}

export function TelegramStatus({ status }) {
    const state = STATE[status.state] ?? { label: status.state, dot: 'stopped' };
    return (
        <span className="wa-status">
            <span className="status-dot" data-status={state.dot} />
            {state.label}
            {status.bot && <b>@{status.bot.username}</b>}
        </span>
    );
}

function TokenForm({ telegram }) {
    const [token, setToken] = useState('');
    const submit = async (e) => {
        e.preventDefault();
        if (await telegram.connect(token)) setToken('');
    };
    return (
        <form className="wa-row" onSubmit={submit}>
            <input
                className="input"
                style={{ flex: 1, minWidth: 0 }}
                placeholder="Token do @BotFather"
                value={token}
                autoComplete="off"
                spellCheck={false}
                onChange={(e) => setToken(e.target.value)}
            />
            <button type="submit" className="btn btn-primary btn-sm" disabled={!token.trim() || telegram.busy !== null}>
                {telegram.busy === 'assistant.telegram.connect' ? 'Validando…' : 'Salvar'}
            </button>
        </form>
    );
}

/** Tela completa, em Configurações. */
export function TelegramSetup({ telegram }) {
    const { status, error, busy, setConversation, setNotices, disconnect } = telegram;
    const configured = status.state !== 'unconfigured';
    const paired = status.state === 'paired';

    return (
        <>
            <ol className="wa-steps">
                <Step n={1} done={configured} title="Criar o bot">
                    {configured ? (
                        <p className="wa-muted">@{status.bot.username}</p>
                    ) : (
                        <>
                            <p className="wa-muted">
                                No <a href="https://t.me/BotFather" target="_blank" rel="noreferrer">@BotFather</a>: <code>/newbot</code>, depois cole o token.
                            </p>
                            <TokenForm telegram={telegram} />
                        </>
                    )}
                </Step>

                <Step n={2} done={paired} title="Parear">
                    {paired ? (
                        <p className="wa-muted">Com {status.chat?.name}.</p>
                    ) : status.link ? (
                        <div className="wa-row">
                            <a className="btn btn-primary btn-sm" href={status.link} target="_blank" rel="noreferrer">
                                Abrir no Telegram
                            </a>
                            <span className="wa-muted">e toque em Iniciar.</span>
                        </div>
                    ) : (
                        <p className="wa-muted">Crie o bot primeiro.</p>
                    )}
                </Step>

                <Step n={3} done={paired && status.conversation} title="Conversar">
                    <Switch
                        checked={paired && status.conversation}
                        disabled={!paired || busy !== null}
                        onChange={setConversation}
                        label="Conversa"
                    />
                    <Switch
                        checked={paired && status.notices}
                        disabled={!paired || !status.conversation || busy !== null}
                        onChange={setNotices}
                        label="Avisos e pedidos de aprovação"
                    />
                </Step>
            </ol>

            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}

            {configured && (
                <footer className="wa-footer">
                    <span className="wa-muted">{status.poller ? '' : 'Escuta parada: reinicie o container app.'}</span>
                    <button type="button" className="btn btn-danger btn-sm" disabled={busy !== null} onClick={disconnect}>
                        Desconectar
                    </button>
                </footer>
            )}
        </>
    );
}

/** Atalho no cabeçalho do painel do assistente; some sem bot pareado. */
// `active`: o painel do assistente está à vista. Escondido, não consulta.
export default function TelegramControl({ active = true }) {
    const [open, setOpen] = useState(false);
    const telegram = useTelegram({ poll: open && active });
    const { status, busy, error, setConversation } = telegram;

    // Status não carregou (Cockpit/Telegram fora): mostra o motivo em vez de sumir.
    if (!status && error) return <span className="assistant-wa assistant-hint" title={error}>Telegram: erro</span>;
    if (!status || status.state !== 'paired') return null;

    return (
        <span className="assistant-wa">
            <button
                type="button"
                className="assistant-head-btn"
                data-on={status.conversation ? '' : undefined}
                onClick={() => setOpen((o) => !o)}
                title={status.conversation ? 'Telegram com a conversa ligada' : 'Telegram, conversa desligada'}
            >
                Telegram
            </button>
            {open && (
                <div className="assistant-wa-pop" role="dialog" aria-label="Telegram">
                    <TelegramStatus status={status} />
                    <Switch checked={status.conversation} disabled={busy !== null} onChange={setConversation} label="Conversar pelo Telegram" />
                    {error && <p className="assistant-error">{error}</p>}
                    <a className="wa-muted" href={route('settings.index')}>
                        Configurações →
                    </a>
                </div>
            )}
        </span>
    );
}
