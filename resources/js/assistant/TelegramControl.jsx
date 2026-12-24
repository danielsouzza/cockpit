// Canal Telegram do assistente: token do @BotFather, pareamento pelo link
// e interruptores. A tela completa fica em Configurações (TelegramSetup);
// o cabeçalho do painel do assistente tem um atalho compacto. Tudo passa
// pelo AssistantTelegramController.
import { getJson, xsrfHeader } from '@/lib/http';
import { useCallback, useEffect, useState } from 'react';
import Help from '@/Components/ui/Help';
import { BranchIcon, ChevronDownIcon, SearchIcon } from '@/Components/ui/icons';
import { Switch } from './channelUi';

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
        saveTopics: (options) => run('assistant.telegram.topics', options),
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
                type="password" aria-label="Token do bot" placeholder="Token do @BotFather"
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

function TopicGroup({ project, selected, toggle, topics, disabled, searching }) {
    const { id, name, fronts } = project;
    const ids = fronts.map((front) => front.id);
    const count = ids.filter((item) => selected.includes(item)).length;
    const [expanded, setExpanded] = useState(false);
    const multiple = ids.length > 1;
    const open = multiple && (expanded || searching);
    const status = (item) => topics.enabled && topics.selected.includes(item) && (
        <small className={topics.linked.includes(item) ? 'linked' : ''}>{topics.linked.includes(item) ? 'Vinculado' : 'Aguardando'}</small>
    );

    return (
        <div className="topic-group">
            <div className="topic-line">
                <label>
                    <input type="checkbox" disabled={disabled} checked={count === ids.length}
                        ref={(node) => { if (node) node.indeterminate = count > 0 && count < ids.length; }}
                        onChange={(e) => toggle(ids, e.target.checked)} />
                    {name}
                </label>
                {multiple ? (
                    <button type="button" aria-expanded={open} aria-label={`Frentes de ${name}`} aria-controls={`fronts-${id}`}
                        onClick={() => setExpanded(!expanded)} disabled={searching}>
                        <BranchIcon /> {count}/{ids.length} frentes <ChevronDownIcon />
                    </button>
                ) : status(id)}
            </div>
            {multiple && (
                <div id={`fronts-${id}`} hidden={!open}>
                    {fronts.map((front) => (
                        <div key={front.id} className="topic-line topic-front">
                            <label>
                                <input type="checkbox" disabled={disabled} checked={selected.includes(front.id)}
                                    onChange={(e) => toggle([front.id], e.target.checked)} />
                                <span>{front.label} <small>{front.branch}</small></span>
                            </label>
                            {status(front.id)}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

function ProjectTopics({ telegram }) {
    const { status: { topics }, busy, saveTopics } = telegram;
    const [query, setQuery] = useState('');
    const [draft, setDraft] = useState(null);
    const { enabled, auto, selected } = draft ?? topics;
    const change = (patch) => setDraft({ enabled, auto, selected, ...patch });
    const submit = async () => {
        if (await saveTopics({ enabled, auto, selected })) setDraft(null);
    };
    const disabled = busy !== null;

    const toggle = (items, checked) => change({
        selected: checked ? [...new Set([...selected, ...items])] : selected.filter((item) => !items.includes(item)),
    });
    const term = query.trim().toLowerCase();
    const groups = topics.projects.filter(({ name, fronts }) =>
        [name, ...fronts.flatMap((f) => [f.label, f.branch])].some((v) => v?.toLowerCase().includes(term)));

    return (
        <section className="pref-topics">
            <h3>Tópicos por projeto <Help label="tópicos">A conversa principal fica com o assistente. Cada frente usa a sessão do Cockpit. Marque o projeto inteiro ou abra a lista de frentes. Desmarcar preserva o histórico no Telegram.</Help></h3>
            <Switch label="Sincronizar tópicos" checked={enabled} disabled={disabled} onChange={(value) => change({ enabled: value })} />
            {enabled && (
                <>
                    <Switch label="Incluir novos projetos e frentes" checked={auto} disabled={disabled} onChange={(value) => change({ auto: value })} />
                    <div className="topic-picker">
                        <div className="topic-filter">
                            <SearchIcon size={16} />
                            <input type="search" aria-label="Buscar projeto, frente ou branch" placeholder="Buscar projeto, frente ou branch" value={query} onChange={(e) => setQuery(e.target.value)} />
                            <small>{selected.length} {selected.length === 1 ? 'tópico' : 'tópicos'}</small>
                        </div>
                        <div className="topic-results">
                            {groups.map((project) => (
                                <TopicGroup key={project.id} {...{ project, selected, toggle, topics, disabled }} searching={Boolean(term)} />
                            ))}
                            {!groups.length && <p className="wa-muted">Nenhum projeto encontrado.</p>}
                        </div>
                    </div>
                </>
            )}
            {(draft || enabled) && (
                <div className="wa-row">
                    <button type="button" className="btn btn-primary btn-sm" disabled={disabled} onClick={submit}>
                        {enabled ? 'Salvar e sincronizar' : 'Desativar tópicos no Cockpit'}
                    </button>
                    {draft && <button type="button" className="btn btn-sm" disabled={disabled} onClick={() => setDraft(null)}>Cancelar</button>}
                </div>
            )}
            {topics.error && <p className="form-error">{topics.error}</p>}
        </section>
    );
}

/** Tela completa, em Configurações. */
export function TelegramSetup({ telegram }) {
    const { status, error, busy, setConversation, setNotices, disconnect } = telegram;
    const configured = status.state !== 'unconfigured';
    const paired = status.state === 'paired';

    return (
        <>
            {!configured && (
                <>
                    <p className="wa-muted">Crie um bot com <code>/newbot</code> no <a href="https://t.me/BotFather" target="_blank" rel="noreferrer">@BotFather</a>.</p>
                    <TokenForm telegram={telegram} />
                </>
            )}
            {!paired && status.link && (
                <div className="wa-row">
                    <a className="btn btn-primary btn-sm" href={status.link} target="_blank" rel="noreferrer">Abrir no Telegram</a>
                    <span className="wa-muted">Toque em Iniciar para parear.</span>
                </div>
            )}
            {paired && (
                <>
                    <div className="pref-controls">
                        <Switch checked={status.conversation} disabled={busy !== null} onChange={setConversation} label="Conversa com o assistente" />
                        <Switch checked={status.notices} disabled={!status.conversation || busy !== null} onChange={setNotices} label="Avisos e pedidos de aprovação" />
                    </div>
                    {status.topics && <ProjectTopics telegram={telegram} />}
                </>
            )}

            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}

            {configured && (
                <footer className="wa-footer">
                    <span className="wa-muted">{status.poller ? (paired ? `Pareado com ${status.chat?.name}` : '') : 'Escuta parada: reinicie o container app.'}</span>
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
                    <a className="wa-muted" href={route('settings.index') + '#telegram'}>
                        Configurações →
                    </a>
                </div>
            )}
        </span>
    );
}
