import AccountUsage from '@/Components/AccountUsage';
import MarkdownView from '@/Components/MarkdownView';
import OpenCodeSettings from '@/Components/OpenCodeSettings';
import CodexSettings from '@/Components/CodexSettings';
import Spinner from '@/Components/Spinner';
import Terminal from '@/Components/Terminal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { getJson, xsrfHeader } from '@/lib/http';
import { speak, stopSpeaking } from '@/assistant/speak';
import Help from '@/Components/ui/Help';
import { CheckIcon, ChevronDownIcon } from '@/Components/ui/icons';
import { Listbox, ListboxButton, ListboxOptions, ListboxOption } from '@headlessui/react';
import '../../css/preferences.css';
import { CopyChip, Switch } from '@/assistant/channelUi';
import { TelegramSetup, TelegramStatus, useTelegram } from '@/assistant/TelegramControl';
import { useWhatsApp, WhatsAppSetup, WhatsAppStatus } from '@/assistant/WhatsAppControl';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const SAMPLE = 'Oi, eu sou o assistente do Cockpit. O projeto terminou e está pronto pra você revisar.';

const GENDER = { female: 'Feminina', male: 'Masculina' };

// "Microsoft Francisca Online (Natural) - Portuguese (Brazil)" → Francisca + Natural.
function describeVoice(v) {
    const natural = /\(natural\)|neural/i.test(`${v.name} ${v.id}`);
    const name = v.name
        .replace(/^(Microsoft|Google)\s+/i, '')
        .replace(/\s+Online/i, '')
        .replace(/\s*\(Natural\)/i, '')
        .replace(/\s+-\s+.*$/, '')
        .trim() || v.name;
    const tags = [v.locale, GENDER[String(v.gender ?? '').toLowerCase()], natural && 'Natural', v.local && 'Offline'].filter(Boolean);
    return { name, tags };
}

function PlayIcon({ playing }) {
    return playing ? (
        <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="6" width="12" height="12" rx="2" /></svg>
    ) : (
        <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5Z" /></svg>
    );
}

function VoiceList({ voices, value, onChange, playingId, onPlay }) {
    const rows = [{ id: '', name: 'Padrão', tags: [] }, ...voices.map((v) => ({ id: v.id, ...describeVoice(v) }))];

    return (
        <div className="voice-list" role="radiogroup" aria-label="Voz">
            {rows.map((row) => (
                <div key={row.id || 'default'} className="voice-row" data-selected={value === row.id ? '' : undefined}>
                    <button type="button" role="radio" aria-checked={value === row.id} className="voice-pick" onClick={() => onChange(row.id)}>
                        <span className="voice-radio" />
                        <span className="voice-name">{row.name}</span>
                        <span className="voice-tags">{row.tags.map((t) => <span key={t} className="voice-tag">{t}</span>)}</span>
                    </button>
                    <button
                        type="button" className="voice-play" onClick={() => onPlay(row.id)}
                        title={playingId === row.id ? 'Parar' : `Ouvir ${row.name}`} aria-label={playingId === row.id ? 'Parar' : `Ouvir ${row.name}`}
                    >
                        <PlayIcon playing={playingId === row.id} />
                    </button>
                </div>
            ))}
        </div>
    );
}

// Vozes do navegador (carregam assíncronas no Chrome: evento voiceschanged).
function useBrowserVoices() {
    const [voices, setVoices] = useState([]);

    useEffect(() => {
        if (!window.speechSynthesis) return undefined;
        const load = () => setVoices(
            window.speechSynthesis.getVoices()
                .filter((v) => v.lang?.toLowerCase().startsWith('pt'))
                .map((v) => ({ id: v.name, name: v.name, locale: v.lang, gender: null, local: v.localService })),
        );
        load();
        window.speechSynthesis.addEventListener('voiceschanged', load);
        return () => window.speechSynthesis.removeEventListener('voiceschanged', load);
    }, []);

    return voices;
}

// Contas do Claude Code: várias logadas, uma principal; login num terminal aqui mesmo.
function ClaudeAccountsSection() {
    const [accounts, setAccounts] = useState(null);
    const [auto, setAuto] = useState(false);
    const [error, setError] = useState(null);
    const [login, setLogin] = useState(null); // { accountId, wsUrl }
    const [newName, setNewName] = useState('');
    const [busy, setBusy] = useState(null);
    const [confirmRemove, setConfirmRemove] = useState(null);

    const call = (url, method = 'POST', body) => getJson(url, {
        method,
        headers: { ...xsrfHeader(), ...(body ? { 'Content-Type': 'application/json' } : {}) },
        ...(body ? { body: JSON.stringify(body) } : {}),
    });

    const load = () => getJson(route('claude-accounts.index'))
        .then((res) => { setAccounts(res.accounts); setAuto(res.auto_switch); return res.accounts; })
        .catch((e) => setError(e.message));

    useEffect(() => { load(); }, []);

    // Login aberto: confere a cada 3s se aquela conta já entrou.
    useEffect(() => {
        if (!login) return undefined;
        const timer = setInterval(() => {
            load().then((list) => {
                if (list?.find((a) => a.id === login.accountId)?.logged_in) closeLogin();
            });
        }, 3000);
        return () => clearInterval(timer);
    }, [login]);

    const act = async (key, fn) => {
        setBusy(key);
        setError(null);
        try {
            await fn();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(null);
        }
    };

    const openLogin = (account) => act(`login-${account.id}`, async () => {
        const res = await call(route('claude-accounts.login', account.id));
        setLogin({ accountId: account.id, wsUrl: res.ws_url });
    });

    const closeLogin = () => {
        if (login) call(route('claude-accounts.login.stop', login.accountId)).catch(() => {});
        setLogin(null);
        load();
    };

    const add = (e) => {
        e.preventDefault();
        act('add', async () => {
            const res = await call(route('claude-accounts.store'), 'POST', { name: newName.trim() });
            setNewName('');
            await load();
            setLogin({ accountId: res.account_id, wsUrl: res.ws_url });
        });
    };

    const makePrimary = (account) => act(`primary-${account.id}`, async () => setAccounts((await call(route('claude-accounts.primary', account.id))).accounts));
    // Limite resetado (ou créditos comprados): a conta volta e quem esperava continua.
    const release = (account) => act(`release-${account.id}`, async () => setAccounts((await call(route('claude-accounts.release', account.id))).accounts));
    const remove = (account) => act(`remove-${account.id}`, async () => {
        setAccounts((await call(route('claude-accounts.destroy', account.id), 'DELETE')).accounts);
        setConfirmRemove(null);
    });

    const loginAccount = login && accounts?.find((a) => a.id === login.accountId);

    const toggleAuto = (enabled) => act('auto', async () => {
        setAuto(enabled);
        const res = await call(route('claude-accounts.auto'), 'PUT', { enabled });
        setAuto(res.auto_switch);
    });

    return (
        <section className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '16px' }}>
            <div>
                <h2 className="card-title" style={{ margin: 0 }}>Contas do Claude <Help label="contas">A conta principal atende o assistente e os projetos sem conta própria. A troca automática usa outra conta disponível ou aguarda a liberação do limite.</Help></h2>
            </div>

            {accounts === null ? (
                <div className="row muted" style={{ gap: '8px', fontSize: '13px' }}><Spinner /> Carregando contas…</div>
            ) : (
                <div className="account-list">
                    {accounts.map((a) => (
                        <div key={a.id} className="account-row">
                            <span className="status-dot" data-status={a.logged_in ? 'idle' : 'stopped'} title={a.logged_in ? 'Logada' : 'Sem login'} />
                            <span className="account-info">
                                <span className="row" style={{ gap: '8px' }}>
                                    <strong>{a.name}</strong>
                                    {a.is_primary && <span className="tag tag-accent">Principal</span>}
                                    {a.limited_until && <span className="tag tag-neutral" title="Bateu no limite de uso">No limite até {limitUntil(a.limited_until)}</span>}
                                </span>
                                <span className="muted truncate-1" style={{ fontSize: '12px' }}>
                                    {a.logged_in === null ? 'agent-runner fora do ar' : a.logged_in ? [a.email, a.organization].filter(Boolean).join(' · ') || 'Logada' : 'Sem login'}
                                </span>
                                <AccountUsage usage={a.usage} />
                            </span>
                            <span className="account-actions">
                                {!a.logged_in && (
                                    <button type="button" className="btn btn-primary btn-sm" disabled={busy === `login-${a.id}`} onClick={() => openLogin(a)}>Entrar</button>
                                )}
                                {a.limited_until && (
                                    <button type="button" className="btn btn-secondary btn-sm" title="Use quando o limite já voltou (reset, créditos): quem estava parado continua" disabled={busy === `release-${a.id}`} onClick={() => release(a)}>
                                        Liberar
                                    </button>
                                )}
                                {!a.is_primary && a.logged_in && (
                                    <button type="button" className="btn btn-secondary btn-sm" disabled={busy === `primary-${a.id}`} onClick={() => makePrimary(a)}>Tornar principal</button>
                                )}
                                {!a.is_primary && !a.is_default && (confirmRemove === a.id ? (
                                    <button type="button" className="btn btn-ghost-danger btn-sm" disabled={busy === `remove-${a.id}`} onClick={() => remove(a)}>Confirmar remoção</button>
                                ) : (
                                    <button type="button" className="btn btn-ghost btn-sm" onClick={() => setConfirmRemove(a.id)}>Remover</button>
                                ))}
                            </span>
                        </div>
                    ))}
                </div>
            )}

            {login && (
                <div className="panel">
                    <div className="panel-body row" style={{ justifyContent: 'space-between' }}>
                        <span>Entrando em <strong>{loginAccount?.name ?? 'conta'}</strong>: digite <code>/login</code> se não pedir sozinho.</span>
                        <button type="button" className="btn btn-secondary btn-sm" onClick={closeLogin}>Fechar</button>
                    </div>
                    <div style={{ height: '380px', overflow: 'hidden' }}>
                        <Terminal key={login.wsUrl} wsUrl={login.wsUrl} onExit={closeLogin} onNotRunning={closeLogin} />
                    </div>
                </div>
            )}

            <Switch label="Trocar de conta ao atingir o limite" checked={auto} disabled={busy === 'auto'} onChange={toggleAuto} />

            <form onSubmit={add} className="row" style={{ gap: '8px' }}>
                <input
                    id="claude-account-name" className="input" maxLength={40} placeholder="Nome da conta (ex.: Empresa)"
                    value={newName} onChange={(e) => setNewName(e.target.value)} style={{ flex: 1, minWidth: 0 }}
                />
                <button type="submit" className="btn btn-secondary" disabled={!newName.trim() || busy === 'add'}>
                    {busy === 'add' ? <Spinner /> : 'Adicionar conta'}
                </button>
            </form>
            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}
        </section>
    );
}

// ~/.claude/CLAUDE.md: o mesmo arquivo do Claude do host — vale em todo
// espaço e fora do Cockpit. Lido/gravado pelo agent-runner.
function InstructionsSection() {
    const [loaded, setLoaded] = useState(null); // { path, content, skills }
    const [content, setContent] = useState('');
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);
    const [saved, setSaved] = useState(false);
    const [tab, setTab] = useState('edit'); // edit | preview

    useEffect(() => {
        getJson(route('settings.instructions'))
            .then((data) => {
                setLoaded(data);
                setContent(data.content);
            })
            .catch((e) => setError(e.message));
    }, []);

    const save = async (e) => {
        e.preventDefault();
        setSaving(true);
        setError(null);
        try {
            const data = await getJson(route('settings.instructions.update'), {
                method: 'PUT',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json' },
                body: JSON.stringify({ content }),
            });
            setLoaded(data);
            setContent(data.content);
            setSaved(true);
            setTimeout(() => setSaved(false), 2000);
        } catch (err) {
            setError(err.message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <form onSubmit={save} className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '12px' }}>
            <div>
                <h2 className="card-title" style={{ margin: 0 }}>Instruções globais <Help label="instruções globais">Todos os agentes leem e podem editar este arquivo do Claude. <code>{loaded?.path ?? 'CLAUDE.md'}</code></Help></h2>
            </div>
            {!loaded && !error && <Spinner />}
            {loaded && (
                <div className="segmented" role="tablist" style={{ alignSelf: 'flex-start' }}>
                    <button type="button" role="tab" className="segmented-item" data-active={tab === 'edit'} aria-selected={tab === 'edit'} onClick={() => setTab('edit')}>Editar</button>
                    <button type="button" role="tab" className="segmented-item" data-active={tab === 'preview'} aria-selected={tab === 'preview'} onClick={() => setTab('preview')}>Visualizar</button>
                </div>
            )}
            {loaded && tab === 'edit' && (
                <textarea
                    className="input mono instructions-editor" rows={12} spellCheck={false}
                    value={content} onChange={(e) => setContent(e.target.value)}
                    placeholder="Ex.: Responda em português. Nunca faça commit sem eu pedir."
                />
            )}
            {loaded && tab === 'preview' && (
                <div className="instructions-preview">
                    <MarkdownView source={content} />
                </div>
            )}
            {loaded?.skills?.length > 0 && (
                <p className="muted" style={{ margin: 0, fontSize: '12.5px' }}>
                    Skills globais: {loaded.skills.map((s) => <code key={s} style={{ marginRight: '6px' }}>/{s}</code>)}
                </p>
            )}
            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}
            {loaded && (
                <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                    {saved && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                    <button type="button" className="btn btn-secondary" disabled={saving || content === loaded.content} onClick={() => setContent(loaded.content)}>Desfazer</button>
                    <button type="submit" className="btn btn-primary" disabled={saving || content === loaded.content}>{saving ? <Spinner /> : 'Salvar'}</button>
                </div>
            )}
        </form>
    );
}

/** "19:30" hoje; "05/12 10:00" em outro dia (limite semanal). */
const limitUntil = (iso) => {
    const d = new Date(iso);
    const time = d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' });
    return d.toDateString() === new Date().toDateString() ? time : `${d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' })} ${time}`;
};

function AssistantSection() {
    const { assistant, assistantModels } = usePage().props;
    // Do Claude Code (AssistantModel::options): família + a versão de hoje.
    const models = assistantModels?.length ? assistantModels : [{ value: null, label: 'Padrão da conta', resolved: null }];
    const { data, setData, transform, put, processing, errors, recentlySuccessful } = useForm({ name: assistant?.name ?? '', answer_approvals: Boolean(assistant?.answer_approvals), model: assistant?.model ?? '', allow_merge: Boolean(assistant?.allow_merge), auto_compaction: assistant?.auto_compaction ?? true });
    const changed = data.name.trim() !== assistant?.name || data.answer_approvals !== Boolean(assistant?.answer_approvals) || data.model !== (assistant?.model ?? '') || data.allow_merge !== Boolean(assistant?.allow_merge) || data.auto_compaction !== (assistant?.auto_compaction ?? true);
    transform((d) => ({ ...d, model: d.model || null }));

    const submit = (e) => {
        e.preventDefault();
        put(route('settings.assistant.update'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '16px' }}>
            <h2 className="card-title" style={{ margin: 0 }}>Assistente <Help label="assistente">O modelo acompanha a versão mais recente da família. A troca ocorre ao fim da resposta atual. Com os pedidos ativos, você pode responder a planos, permissões e perguntas pelo assistente. Reabra os terminais após mudar permissões.</Help></h2>
            <div className="field">
                <label htmlFor="assistant-name">Nome</label>
                <input
                    id="assistant-name" className="input" maxLength={30} value={data.name}
                    placeholder="Assistente" onChange={(e) => setData('name', e.target.value)}
                />
                {errors.name && <p className="form-error">{errors.name}</p>}
            </div>
            <div className="field">
                <label htmlFor="assistant-model">Modelo</label>
                <Listbox value={data.model} onChange={(model) => setData('model', model)}>
                    <ListboxButton id="assistant-model" className="input pref-select">
                        {models.find((m) => (m.value ?? '') === data.model)?.label ?? data.model}
                        <ChevronDownIcon size={15} />
                    </ListboxButton>
                    <ListboxOptions anchor="bottom start" className="pref-menu">
                        {models.map((m) => (
                            <ListboxOption key={m.value ?? ''} value={m.value ?? ''}>
                                {m.label} <small>{m.resolved}</small><CheckIcon />
                            </ListboxOption>
                        ))}
                    </ListboxOptions>
                </Listbox>
                {errors.model && <p className="form-error">{errors.model}</p>}
            </div>
            <div className="pref-controls">
                <Switch checked={data.answer_approvals} onChange={(v) => setData('answer_approvals', v)} label="Responder pedidos pelo assistente" />
                <Switch checked={data.allow_merge} onChange={(v) => setData('allow_merge', v)} label="Permitir merge de PRs pelos projetos" />
                <p className="wa-muted">Libera qualquer <code>gh pr merge</code> no terminal do projeto. Merge na main pode publicar.</p>
                <Switch checked={data.auto_compaction} onChange={(v) => setData('auto_compaction', v)} label="Compactar contexto automaticamente" />
                {data.auto_compaction !== (assistant?.auto_compaction ?? true) && <p className="wa-muted">Reabra as sessões após salvar.</p>}
            </div>
            <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                {recentlySuccessful && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                <button type="submit" className="btn btn-primary" disabled={processing || !data.name.trim() || !changed}>
                    {processing ? <Spinner /> : 'Salvar'}
                </button>
            </div>
        </form>
    );
}

function WhatsAppSection({ active }) {
    const whatsapp = useWhatsApp({ poll: active });
    const { status } = whatsapp;

    return (
        <section className="card wa-card">
            <header className="wa-head">
                <div>
                    <h2 className="card-title" style={{ margin: 0 }}>WhatsApp</h2>
                </div>
                {status && <WhatsAppStatus status={status} />}
            </header>
            {!status && <Spinner />}
            {status?.state === 'unavailable' && (
                <div className="callout wa-row">
                    <span>O container do WhatsApp não está rodando. Suba com</span>
                    <CopyChip text="docker compose up -d whatsapp" />
                </div>
            )}
            {status && status.state !== 'unavailable' && <WhatsAppSetup whatsapp={whatsapp} />}
        </section>
    );
}

const OS_LABEL = { macos: 'macOS', linux: 'Linux', wsl: 'Windows (WSL)', custom: 'comando próprio' };

/** Manter o computador acordado: o ajudante do host (bin/cockpit-awake) é quem segura. */
function KeepAwakeSection({ active }) {
    const [status, setStatus] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        if (!active) return;
        const refresh = () => getJson(route('settings.keep-awake')).then(setStatus).catch(() => {});
        refresh();
        const timer = window.setInterval(refresh, 3000);
        return () => window.clearInterval(timer);
    }, [active]);

    const toggle = async (on) => {
        setBusy(true);
        setError(null);
        try {
            setStatus(
                await getJson(route('settings.keep-awake.update'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
                    body: JSON.stringify({ on }),
                }),
            );
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    };

    const online = status?.helper === 'running';
    const dot = !online ? 'stopped' : status.active ? 'running' : 'idle';
    const label = !status
        ? ''
        : !online
          ? 'Ajudante do host fora'
          : status.active
            ? `Acordado · ${status.command}`
            : status.supported
              ? 'Pode dormir'
              : 'Sem suporte neste sistema';

    return (
        <section className="card wa-card">
            <header className="wa-head">
                <div>
                    <h2 className="card-title" style={{ margin: 0 }}>Energia <Help label="energia">Mantenha o sistema e a tela ligados enquanto os agentes trabalham. Você também pode pedir isso ao assistente.</Help></h2>
                </div>
                {status && (
                    <span className="wa-status">
                        <span className="status-dot" data-status={dot} />
                        {label}
                    </span>
                )}
            </header>
            {!status && <Spinner />}
            {status && (
                <label className="wa-switch" data-disabled={busy ? '' : undefined}>
                    <input type="checkbox" role="switch" checked={status.wanted} disabled={busy} onChange={(e) => toggle(e.target.checked)} />
                    <span className="wa-switch-track" aria-hidden="true" />
                    <span>Manter o computador e a tela ligados</span>
                </label>
            )}
            {status && !online && (
                <div className="callout wa-row">
                    <span>Quem segura o computador acordado é um ajudante no próprio computador, fora dos containers. Instale uma vez, na pasta do Cockpit:</span>
                    <CopyChip text="bin/cockpit awake install" />
                </div>
            )}
            {online && status.os && <p className="wa-muted" style={{ margin: 0 }}>Sistema: {OS_LABEL[status.os] ?? status.os}.</p>}
            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}
        </section>
    );
}

function TelegramSection({ active }) {
    const telegram = useTelegram({ poll: active });
    const { status } = telegram;

    return (
        <section className="card wa-card">
            <header className="wa-head">
                <div>
                    <h2 className="card-title" style={{ margin: 0 }}>Telegram</h2>
                </div>
                {status && <TelegramStatus status={status} />}
            </header>
            {status ? <TelegramSetup telegram={telegram} /> : <Spinner />}
        </section>
    );
}

function VoiceSection({ voice, providers }) {
    const { assistant } = usePage().props;
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({ provider: voice.provider, voice: voice.voice ?? '' });
    const browserVoices = useBrowserVoices();
    const [server, setServer] = useState({ loading: false, error: null, voices: [] });
    // id da voz tocando agora ('' = Padrão, null = nada).
    const [playingId, setPlayingId] = useState(null);

    useEffect(() => {
        if (data.provider === 'browser') return undefined;
        const controller = new AbortController();
        setServer({ loading: true, error: null, voices: [] });
        getJson(route('settings.voices', { provider: data.provider }), { signal: controller.signal })
            .then((res) => setServer({ loading: false, error: null, voices: res.voices }))
            .catch((e) => { if (!controller.signal.aborted) setServer({ loading: false, error: e.message, voices: [] }); });
        return () => controller.abort();
    }, [data.provider]);

    useEffect(() => () => stopSpeaking(), []);

    const voices = data.provider === 'browser' ? browserVoices : server.voices;

    const pickProvider = (id) => setData((d) => ({ ...d, provider: id, voice: id === voice.provider ? voice.voice ?? '' : '' }));

    const play = async (id) => {
        if (playingId === id) {
            stopSpeaking();
            setPlayingId(null);
            return;
        }
        setPlayingId(id);
        await speak(SAMPLE, { provider: data.provider, voice: id || null });
        setPlayingId((current) => (current === id ? null : current));
    };

    const submit = (e) => {
        e.preventDefault();
        put(route('settings.voice.update'), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="card" style={{ padding: '18px', display: 'flex', flexDirection: 'column', gap: '16px' }}>
            <div>
                <h2 className="card-title" style={{ margin: 0 }}>Sintetizador de voz</h2>
                <p className="muted" style={{ margin: '4px 0 0', fontSize: '13px' }}>Voz do {assistant?.name || 'assistente'}.</p>
            </div>

            <div className="field">
                <label>Provedor</label>
                <div className="segmented" style={{ alignSelf: 'flex-start' }}>
                    {providers.map((p) => (
                        <button
                            key={p.id} type="button" className="segmented-item"
                            data-active={data.provider === p.id} disabled={!p.available}
                            title={p.available ? p.label : `${p.label}: conecte em Integrações`}
                            onClick={() => pickProvider(p.id)}
                        >
                            {p.label}
                        </button>
                    ))}
                </div>
                {providers.some((p) => !p.available) && (
                    <p className="form-hint" style={{ margin: '6px 0 0' }}>
                        <Link href={route('integrations.index')}>Conectar ElevenLabs ou Azure</Link>
                    </p>
                )}
                {errors.provider && <p className="form-error">{errors.provider}</p>}
            </div>

            <div className="field">
                <label>Voz</label>
                {server.loading && data.provider !== 'browser' ? (
                    <div className="row muted" style={{ gap: '8px', fontSize: '13px' }}><Spinner /> Carregando vozes…</div>
                ) : (
                    <VoiceList voices={voices} value={data.voice} onChange={(id) => setData('voice', id)} playingId={playingId} onPlay={play} />
                )}
                {server.error && data.provider !== 'browser' && <p className="form-error">{server.error}</p>}
            </div>

            <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                {recentlySuccessful && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                <button type="submit" className="btn btn-primary" disabled={processing}>{processing ? <Spinner /> : 'Salvar'}</button>
            </div>
        </form>
    );
}

const sections = [
    ['Contas', [
        ['claude', 'Claude', ClaudeAccountsSection, 'M12 3v18M3 12h18M5 5l14 14M5 19 19 5'],
        ['codex', 'Codex', CodexSettings, 'M7 7l-5 5 5 5m10-10 5 5-5 5M14 4l-4 16'],
        ['opencode', 'OpenCode', OpenCodeSettings, 'M3 4h18v16H3zM7 9l3 3-3 3m6 0h4'],
    ]],
    ['Preferências', [
        ['assistente', 'Assistente', AssistantSection, 'M12 2l2.6 7.4L22 12l-7.4 2.6L12 22l-2.6-7.4L2 12l7.4-2.6z'],
        ['instrucoes', 'Instruções', InstructionsSection, 'M5 3h14v18H5zM9 8h6m-6 4h6m-6 4h3'],
        ['voz', 'Voz', VoiceSection, 'M3 10v4m4-8v12m5-16v20m5-15v10m4-7v4'],
        ['energia', 'Energia', KeepAwakeSection, 'M12 2v10M6 5a9 9 0 1 0 12 0'],
    ]],
    ['Canais', [
        ['telegram', 'Telegram', TelegramSection, 'M2 11L22 3l-4 18-7-6 6-7-9 6zM8 14l1 6 3-4'],
        ['whatsapp', 'WhatsApp', WhatsAppSection, 'M4 17a9.5 9.5 0 1 1 4 3l-6 2zM8 8q1 7 8 8'],
    ]],
];
const panels = sections.flatMap(([, items]) => items);
const currentSection = () => panels.find(([id]) => location.hash === '#' + id)?.[0] ?? 'claude';

function PreferencesPanel({ active, component: Component, ...props }) {
    // Mantém formulários já abertos para preservar edições ao navegar.
    const [visited, setVisited] = useState(active);
    useEffect(() => { if (active) setVisited(true); }, [active]);
    if (!visited && !active) return null;
    return <div hidden={!active}><Component active={active} {...props} /></div>;
}

export default function Settings({ voice, providers }) {
    const [section, setSection] = useState(currentSection);
    useEffect(() => {
        const sync = () => setSection(currentSection());
        window.addEventListener('hashchange', sync);
        return () => window.removeEventListener('hashchange', sync);
    }, []);

    return (
        <AuthenticatedLayout>
            <Head title="Configurações" />
            <div className="page prefs">
                <h1 className="page-title">Configurações</h1>
                <div className="pref-layout">
                    <nav aria-label="Seções de configurações">
                        {sections.map(([category, items]) => (
                            <div key={category}>
                                <strong>{category}</strong>
                                {items.map(([id, label, , path]) => (
                                    <a key={id} href={'#' + id} aria-current={section === id ? 'page' : undefined}>
                                        <svg width="17" height="17" viewBox="0 0 24 24" stroke="currentColor" fill="none" strokeWidth="1.7" strokeLinejoin="round" strokeLinecap="round" aria-hidden="true"><path d={path} /></svg>
                                        {label}
                                    </a>
                                ))}
                            </div>
                        ))}
                    </nav>
                    <div className="pref-content">
                        {panels.map(([id, , Component]) => (
                            <PreferencesPanel key={id} component={Component} active={section === id} voice={voice} providers={providers} />
                        ))}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
