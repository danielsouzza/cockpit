import AccountUsage from '@/Components/AccountUsage';
import MarkdownView from '@/Components/MarkdownView';
import OpenCodeSettings from '@/Components/OpenCodeSettings';
import CodexSettings from '@/Components/CodexSettings';
import Spinner from '@/Components/Spinner';
import Terminal from '@/Components/Terminal';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { getJson, xsrfHeader } from '@/lib/http';
import { speak, stopSpeaking } from '@/assistant/speak';
import { CopyChip } from '@/assistant/channelUi';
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
                <h2 className="card-title" style={{ margin: 0 }}>Contas do Claude</h2>
                <p className="muted" style={{ margin: '4px 0 0', fontSize: '13px' }}>A principal é usada pelo assistente e pelos projetos sem conta própria; trocar a principal leva os dois junto. Com a troca automática, quem bate no limite passa para outra conta livre e, sem nenhuma livre, volta sozinho quando uma liberar.</p>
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

            <label className="check">
                <input type="checkbox" checked={auto} disabled={busy === 'auto'} onChange={(e) => toggleAuto(e.target.checked)} />
                Trocar de conta automaticamente quando um projeto bater no limite
            </label>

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
                <h2 className="card-title" style={{ margin: 0 }}>Instruções globais (CLAUDE.md)</h2>
                <p className="muted" style={{ margin: '4px 0 0', fontSize: '13px' }}>
                    Todo agente lê antes de começar, em qualquer espaço. É o mesmo arquivo do Claude no seu computador, e os agentes também podem editá-lo.
                    {loaded && <> <code>{loaded.path}</code></>}
                </p>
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
            <h2 className="card-title" style={{ margin: 0 }}>Assistente</h2>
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
                <select id="assistant-model" className="input" value={data.model} onChange={(e) => setData('model', e.target.value)}>
                    {models.map((m) => <option key={m.value ?? ''} value={m.value ?? ''}>{m.label}</option>)}
                </select>
                <p className="muted" style={{ margin: '4px 0 0', fontSize: '12.5px' }}>
                    {(() => {
                        const resolved = models.find((m) => (m.value ?? '') === data.model)?.resolved;
                        return resolved ? `Em uso: ${resolved}. ` : '';
                    })()}
                    Acompanha a mais nova da família: quando sair uma versão nova, passa para ela ao atualizar o Claude Code. Com o assistente aberto, troca na hora (ou ao fim da resposta em andamento).
                </p>
                {errors.model && <p className="form-error">{errors.model}</p>}
            </div>
            <label className="row" style={{ gap: '8px', alignItems: 'flex-start', cursor: 'pointer' }}>
                <input type="checkbox" checked={data.answer_approvals} onChange={(e) => setData('answer_approvals', e.target.checked)} style={{ marginTop: '3px' }} />
                <span>
                    Responder pedidos dos projetos pelo assistente
                    <span className="muted" style={{ display: 'block', fontSize: '12.5px' }}>
                        Planos, permissões e perguntas: ele te conta (no Cockpit ou no WhatsApp) e responde quando você mandar. O modal continua valendo.
                    </span>
                </span>
            </label>
            <label className="row" style={{ gap: '8px', alignItems: 'flex-start', cursor: 'pointer' }}>
                <input type="checkbox" checked={data.allow_merge} onChange={(e) => setData('allow_merge', e.target.checked)} style={{ marginTop: '3px' }} />
                <span>
                    Deixar os projetos fazerem merge de PR quando você pedir pelo assistente
                    <span className="muted" style={{ display: 'block', fontSize: '12.5px' }}>
                        Libera o <code>gh pr merge</code> no .claude/settings.json de cada projeto, sem a trava do modo auto. Vale para qualquer merge que o terminal do projeto rodar, e merge na main pode publicar. Terminal já aberto pode precisar reabrir para valer.
                    </span>
                </span>
            </label>
            <label className="row" style={{ gap: '8px', alignItems: 'flex-start', cursor: 'pointer' }}>
                <input type="checkbox" checked={data.auto_compaction} onChange={(e) => setData('auto_compaction', e.target.checked)} style={{ marginTop: '3px' }} />
                <span>
                    Compactação automática do Claude
                    <span className="muted" style={{ display: 'block', fontSize: '12.5px' }}>
                        Reabra as sessões após salvar.
                    </span>
                </span>
            </label>
            <div className="row" style={{ gap: '8px', justifyContent: 'flex-end' }}>
                {recentlySuccessful && <span className="muted" style={{ fontSize: '13px' }}>Salvo</span>}
                <button type="submit" className="btn btn-primary" disabled={processing || !data.name.trim() || !changed}>
                    {processing ? <Spinner /> : 'Salvar'}
                </button>
            </div>
        </form>
    );
}

function WhatsAppSection() {
    const whatsapp = useWhatsApp({ poll: true });
    const { status } = whatsapp;

    return (
        <section className="card wa-card">
            <header className="wa-head">
                <div>
                    <h2 className="card-title" style={{ margin: 0 }}>WhatsApp do assistente</h2>
                    <p className="wa-muted">Converse com o assistente pelo celular, no chat com você mesmo.</p>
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
function KeepAwakeSection() {
    const [status, setStatus] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        const refresh = () => getJson(route('settings.keep-awake')).then(setStatus).catch(() => {});
        refresh();
        const timer = window.setInterval(refresh, 3000);
        return () => window.clearInterval(timer);
    }, []);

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
                    <h2 className="card-title" style={{ margin: 0 }}>Manter o computador acordado</h2>
                    <p className="wa-muted">Para os agentes seguirem rodando com você longe. Também dá para pedir ao assistente: "mantenha-se acordado", "pode dormir".</p>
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
                    <span>{status.wanted ? 'Manter acordado (sistema e tela)' : 'Deixar dormir normalmente'}</span>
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

/** Contas do GitHub: traz as do `gh` do computador (o ajudante do host roda o `gh`). */
function GitHubSyncSection() {
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState(null);
    const [error, setError] = useState(null);

    const sync = async () => {
        setBusy(true);
        setError(null);
        setResult(null);
        try {
            setResult(await getJson(route('settings.github.sync'), { method: 'POST', headers: xsrfHeader() }));
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    };

    const logins = (list) => list.map((l) => `@${l}`).join(', ');
    const lines = !result
        ? []
        : [
              result.added.length > 0 && `Novas: ${logins(result.added)}.`,
              result.updated.length > 0 && `Token atualizado: ${logins(result.updated)}.`,
              result.unchanged.length > 0 && `Já estavam iguais: ${logins(result.unchanged)}.`,
              ...Object.entries(result.failed).map(([login, message]) => `@${login} recusada pelo GitHub: ${message}`),
              ...result.pinned.map((p) => `${p.project} agora usa ${p.account}.`),
              result.restarted > 0 && `${result.restarted} ${result.restarted === 1 ? 'Claude aberto subiu' : 'Claudes abertos subiram'} de novo com as contas novas.`,
          ].filter(Boolean);

    return (
        <section className="card wa-card">
            <header className="wa-head">
                <div>
                    <h2 className="card-title" style={{ margin: 0 }}>Contas do GitHub</h2>
                    <p className="wa-muted">
                        Traz as contas do <code>gh</code> deste computador para o Cockpit. Todo Claude recebe todas as contas, com a do projeto ativa
                        (dá para trocar lá dentro com <code>gh auth switch</code>). Cada projeto fica com a conta que enxerga o repositório dele.
                    </p>
                </div>
                <button type="button" className="btn btn-secondary" disabled={busy} onClick={sync}>
                    {busy ? 'Sincronizando...' : 'Sincronizar com o gh do Mac'}
                </button>
            </header>
            {lines.length > 0 && (
                <ul className="wa-muted" style={{ margin: 0, paddingLeft: '18px' }}>
                    {lines.map((line) => (
                        <li key={line}>{line}</li>
                    ))}
                </ul>
            )}
            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}
        </section>
    );
}

function TelegramSection() {
    const telegram = useTelegram({ poll: true });
    const { status } = telegram;

    return (
        <section className="card wa-card">
            <header className="wa-head">
                <div>
                    <h2 className="card-title" style={{ margin: 0 }}>Telegram do assistente</h2>
                    <p className="wa-muted">Converse e aprove pedidos pelo seu bot.</p>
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

export default function Settings({ voice, providers }) {
    return (
        <AuthenticatedLayout>
            <Head title="Configurações" />
            <div className="page page-narrow">
                <header className="page-header">
                    <div>
                        <h1 className="page-title">Configurações</h1>
                    </div>
                </header>
                <div className="stack" style={{ gap: '16px' }}>
                    <ClaudeAccountsSection />
                    <GitHubSyncSection />
                    <OpenCodeSettings />
                    <CodexSettings />
                    <InstructionsSection />
                    <AssistantSection />
                    <TelegramSection />
                    <WhatsAppSection />
                    <KeepAwakeSection />
                    <VoiceSection voice={voice} providers={providers} />
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
