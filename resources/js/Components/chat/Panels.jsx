import MarkdownView from '@/Components/MarkdownView';
import { xsrfHeader } from '@/lib/http';
import { router } from '@inertiajs/react';
import { Fragment, useEffect, useMemo, useState } from 'react';
import { IconBack, IconClose, IconCopy } from './icons';

/** Painel sobre o chat (menu / → Customize, Context, Settings). */
export function Panel({ title, onClose, children, actions }) {
    useEffect(() => {
        const onKey = (e) => e.key === 'Escape' && onClose();
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return (
        <div className="cc-panel">
            <div className="cc-panel-head">
                <button type="button" className="cc-icon-btn" onClick={onClose} title="Voltar"><IconBack /></button>
                <span className="cc-panel-title">{title}</span>
                <span className="cc-grow" />
                {actions}
                <button type="button" className="cc-icon-btn" onClick={onClose} title="Fechar"><IconClose /></button>
            </div>
            <div className="cc-panel-body">{children}</div>
        </div>
    );
}

/** Carrega dados do runner; `reload` refaz. */
function useRpc(rpc, op, args) {
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const key = JSON.stringify(args ?? {});
    const load = () => rpc(op, args).then(setData, (e) => setError(e.message));
    useEffect(() => {
        load();
    }, [op, key]);
    return { data, setData, error, setError, reload: load };
}

const Loading = ({ error }) => <div className="cc-panel-empty">{error ?? 'Carregando…'}</div>;

const LOGIN_KEY = 'cockpit.mcp-login';

export function McpPanel({ rpc, onClose }) {
    const { data, setData, error } = useRpc(rpc, 'mcp_status');
    const [busy, setBusy] = useState(null);
    // Login em andamento: { name, url } — url é o endereço de retorno colado.
    // Guardado na aba: fechar e reabrir o painel não perde o campo.
    const [login, setLoginState] = useState(() => JSON.parse(sessionStorage.getItem(LOGIN_KEY) ?? 'null'));
    const [loginError, setLoginError] = useState(null);
    const setLogin = (v) => {
        setLoginState(v);
        if (v) sessionStorage.setItem(LOGIN_KEY, JSON.stringify(v));
        else sessionStorage.removeItem(LOGIN_KEY);
    };
    const act = (op, args) => {
        setBusy(args.name);
        rpc(op, args).then(setData).catch(() => {}).finally(() => setBusy(null));
    };
    const authenticate = (name) => {
        setBusy(name);
        setLoginError(null);
        // Aba aberta já no clique: depois do await o navegador bloqueia o popup.
        const tab = window.open('', '_blank');
        rpc('mcp_authenticate', { name })
            .then((r) => {
                if (!r?.authUrl) {
                    tab?.close();
                    return rpc('mcp_status').then(setData);
                }
                if (tab) tab.location.href = r.authUrl;
                else window.open(r.authUrl, '_blank');
                setLogin({ name, url: '' });
            })
            .catch((e) => {
                tab?.close();
                setLoginError(e.message);
            })
            .finally(() => setBusy(null));
    };
    const finishLogin = (e) => {
        e.preventDefault();
        setBusy(login.name);
        setLoginError(null);
        rpc('mcp_oauth_callback', { name: login.name, url: login.url.trim() })
            .then((d) => {
                setData(d);
                setLogin(null);
            })
            .catch((err) => setLoginError(err.message))
            .finally(() => setBusy(null));
    };
    return (
        <Panel title="Servidores MCP" onClose={onClose}>
            {!data ? <Loading error={error} /> : data.length === 0 ? <div className="cc-panel-empty">Nenhum servidor</div> : (
                <div className="cc-list">
                    {loginError && <div className="cc-panel-empty">{loginError}</div>}
                    {data.map((s) => (
                        <Fragment key={s.name}>
                        <div className="cc-row">
                            <span className="cc-status" data-status={s.status} title={s.status} />
                            <span className="cc-row-main">
                                <span>{s.name}</span>
                                <span className="cc-row-sub">{s.status}{s.tools ? ` · ${s.tools.length} tools` : ''}{s.scope ? ` · ${s.scope}` : ''}</span>
                            </span>
                            {s.status === 'needs-auth' && (
                                <button type="button" className="btn btn-primary btn-xs" disabled={busy === s.name} onClick={() => authenticate(s.name)}>Autenticar</button>
                            )}
                            {s.status !== 'disabled' && (
                                <button type="button" className="btn btn-secondary btn-xs" disabled={busy === s.name} onClick={() => act('mcp_reconnect', { name: s.name })}>Reconectar</button>
                            )}
                            <button type="button" className="btn btn-secondary btn-xs" disabled={busy === s.name} onClick={() => act('mcp_toggle', { name: s.name, enabled: s.status === 'disabled' })}>
                                {s.status === 'disabled' ? 'Ativar' : 'Desativar'}
                            </button>
                        </div>
                        {login?.name === s.name && (
                            <form className="cc-form-row" onSubmit={finishLogin}>
                                <input className="cc-field" autoFocus value={login.url} onChange={(e) => setLogin({ ...login, url: e.target.value })} placeholder="Cole o endereço localhost:…/callback?code=…" />
                                <button type="submit" className="btn btn-primary btn-xs" disabled={!login.url.trim() || busy === login.name}>Concluir</button>
                                <button type="button" className="cc-icon-btn" title="Cancelar" onClick={() => setLogin(null)}><IconClose size={14} /></button>
                            </form>
                        )}
                        </Fragment>
                    ))}
                </div>
            )}
        </Panel>
    );
}

const SOURCES = { local: 'Local (.claude/settings.local.json)', project: 'Projeto (.claude/settings.json)', user: 'Usuário (~/.claude/settings.json)' };
const BEHAVIORS = { allow: 'Permitir', ask: 'Perguntar', deny: 'Negar' };

export function PermissionsPanel({ rpc, onClose }) {
    const { data, setData, error, setError } = useRpc(rpc, 'settings');
    const [rule, setRule] = useState('');
    const [behavior, setBehavior] = useState('allow');
    const [source, setSource] = useState('local');

    const run = (op, args) => rpc(op, args).then(setData, (e) => setError(e.message));

    return (
        <Panel title="Permissões" onClose={onClose}>
            {!data ? <Loading error={error} /> : (
                <>
                    <form className="cc-form-row" onSubmit={(e) => { e.preventDefault(); run('add_permission_rule', { source, behavior, rule }).then(() => setRule('')); }}>
                        <select className="cc-select" value={behavior} onChange={(e) => setBehavior(e.target.value)}>
                            {Object.entries(BEHAVIORS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                        <input className="cc-field" value={rule} onChange={(e) => setRule(e.target.value)} placeholder="Bash(npm run test:*)" />
                        <select className="cc-select" value={source} onChange={(e) => setSource(e.target.value)}>
                            {Object.keys(SOURCES).map((s) => <option key={s} value={s}>{s}</option>)}
                        </select>
                        <button type="submit" className="btn btn-primary btn-xs" disabled={!rule.trim()}>Adicionar</button>
                    </form>
                    {Object.entries(SOURCES).map(([src, label]) => {
                        const perms = data[src]?.permissions ?? {};
                        const rows = Object.keys(BEHAVIORS).flatMap((b) => (perms[b] ?? []).map((r) => [b, r]));
                        if (!rows.length) return null;
                        return (
                            <div key={src} className="cc-group">
                                <div className="cc-group-title">{label}</div>
                                {rows.map(([b, r]) => (
                                    <div key={`${b}-${r}`} className="cc-row">
                                        <span className="cc-tag" data-kind={b}>{BEHAVIORS[b]}</span>
                                        <code className="cc-row-main">{r}</code>
                                        <button type="button" className="cc-icon-btn" title="Remover" onClick={() => run('remove_permission_rule', { source: src, behavior: b, rule: r })}><IconClose size={14} /></button>
                                    </div>
                                ))}
                            </div>
                        );
                    })}
                </>
            )}
        </Panel>
    );
}

export function HooksPanel({ rpc, onClose }) {
    const { data, error } = useRpc(rpc, 'settings');
    return (
        <Panel title="Hooks" onClose={onClose}>
            {!data ? <Loading error={error} /> : (
                Object.entries(SOURCES).map(([src, label]) => {
                    const hooks = data[src]?.hooks ?? {};
                    const events = Object.entries(hooks);
                    if (!events.length) return null;
                    return (
                        <div key={src} className="cc-group">
                            <div className="cc-group-title">{label}</div>
                            {events.map(([event, matchers]) =>
                                (matchers ?? []).map((m, i) => (
                                    <div key={`${event}-${i}`} className="cc-row cc-row-top">
                                        <span className="cc-tag">{event}</span>
                                        <span className="cc-row-main">
                                            {m.matcher && <span className="cc-row-sub">matcher: {m.matcher}</span>}
                                            {(m.hooks ?? []).map((h, j) => <code key={j} className="cc-code-line">{h.command ?? h.type}</code>)}
                                        </span>
                                    </div>
                                )),
                            )}
                        </div>
                    );
                })
            )}
        </Panel>
    );
}

export function StatusPanel({ rpc, onClose }) {
    const { data, error } = useRpc(rpc, 'status');
    const rows = data && [
        ['Versão', data.version],
        ['Sessão', data.sessionId],
        ['Pasta', data.cwd],
        ['Modelo', data.model],
        ['Modo', data.permissionMode],
        ['Conta', data.account?.email],
        ['Organização', data.account?.organization],
        ['Plano', data.account?.subscriptionType],
        ['Config', data.configDir],
    ];
    return (
        <Panel title="Status" onClose={onClose}>
            {!data ? <Loading error={error} /> : (
                <>
                    <dl className="cc-kv">
                        {rows.filter(([, v]) => v).map(([k, v]) => (
                            <div key={k}><dt>{k}</dt><dd>{v}</dd></div>
                        ))}
                    </dl>
                    {data.mcp?.length > 0 && (
                        <div className="cc-group">
                            <div className="cc-group-title">MCP</div>
                            {data.mcp.map((s) => (
                                <div key={s.name} className="cc-row"><span className="cc-status" data-status={s.status} /><span className="cc-row-main">{s.name}</span><span className="cc-row-sub">{s.status}</span></div>
                            ))}
                        </div>
                    )}
                </>
            )}
        </Panel>
    );
}

export function AccountPanel({ rpc, onClose }) {
    const { data, error } = useRpc(rpc, 'account');
    const ctx = data?.context;
    const pct = ctx?.percentage ?? (ctx?.totalTokens && ctx?.maxTokens ? (ctx.totalTokens / ctx.maxTokens) * 100 : null);
    return (
        <Panel title="Conta e uso" onClose={onClose}>
            {!data ? <Loading error={error} /> : (
                <>
                    <dl className="cc-kv">
                        {[['Conta', data.account?.email], ['Organização', data.account?.organization], ['Plano', data.account?.subscriptionType], ['Último turno', data.lastResult?.cost != null ? `US$ ${data.lastResult.cost.toFixed(4)} · ${Math.round((data.lastResult.durationMs ?? 0) / 1000)}s` : null]]
                            .filter(([, v]) => v)
                            .map(([k, v]) => <div key={k}><dt>{k}</dt><dd>{v}</dd></div>)}
                    </dl>
                    {ctx && (
                        <div className="cc-group">
                            <div className="cc-group-title">Contexto {pct != null && `· ${Math.round(pct)}%`}</div>
                            {pct != null && <div className="cc-bar"><span style={{ width: `${Math.min(100, pct)}%` }} /></div>}
                            {(ctx.categories ?? []).filter((c) => c.tokens > 0).map((c) => (
                                <div key={c.name} className="cc-row"><span className="cc-row-main">{c.name}</span><span className="cc-row-sub">{c.tokens.toLocaleString('pt-BR')} tokens</span></div>
                            ))}
                        </div>
                    )}
                </>
            )}
        </Panel>
    );
}

export function OutputStylePanel({ state, rpc, onClose }) {
    const styles = state?.outputStyles?.length ? state.outputStyles : ['default'];
    return (
        <Panel title="Estilos de saída" onClose={onClose}>
            <div className="cc-list">
                {styles.map((s) => (
                    <button key={s} type="button" className="cc-row cc-row-btn" data-active={state?.outputStyle === s ? '' : undefined} onClick={() => rpc('set_output_style', { style: s }).then(onClose).catch(() => {})}>
                        <span className="cc-radio" data-on={state?.outputStyle === s ? '' : undefined} />
                        <span className="cc-row-main">{s}</span>
                    </button>
                ))}
            </div>
        </Panel>
    );
}

export function MemoryPanel({ rpc, onClose }) {
    const { data, setData, error } = useRpc(rpc, 'memory');
    const [open, setOpen] = useState(null);
    return (
        <Panel title="Memória" onClose={onClose}>
            {!data ? <Loading error={error} /> : data.length === 0 ? <div className="cc-panel-empty">Nada guardado ainda</div> : (
                <div className="cc-list">
                    {data.map((m) => (
                        <div key={m.name} className="cc-mem">
                            <div className="cc-row">
                                <button type="button" className="cc-row-main cc-link" onClick={() => setOpen(open === m.name ? null : m.name)}>{m.name.replace(/\.md$/, '')}</button>
                                {m.name !== 'MEMORY.md' && (
                                    <button type="button" className="cc-icon-btn" title="Apagar" onClick={() => rpc('delete_memory', { name: m.name }).then(setData).catch(() => {})}><IconClose size={14} /></button>
                                )}
                            </div>
                            {open === m.name && <div className="cc-mem-body"><MarkdownView source={m.content} empty="" /></div>}
                        </div>
                    ))}
                </div>
            )}
        </Panel>
    );
}

export function InstructionsPanel({ rpc, onClose }) {
    const { data, setData, error, setError } = useRpc(rpc, 'instructions');
    const [current, setCurrent] = useState(0);
    const [draft, setDraft] = useState(null);
    const [saved, setSaved] = useState(false);
    const file = data?.[current];

    useEffect(() => {
        setDraft(file?.content ?? '');
        setSaved(false);
    }, [file?.path, file?.content]);

    const save = () =>
        rpc('save_instruction', { path: file.path, content: draft }).then((d) => {
            setData(d);
            setSaved(true);
        }, (e) => setError(e.message));

    return (
        <Panel
            title="Instruções (CLAUDE.md)"
            onClose={onClose}
            actions={file && <button type="button" className="btn btn-primary btn-xs" disabled={draft === file.content} onClick={save}>{saved && draft === file.content ? 'Salvo' : 'Salvar'}</button>}
        >
            {!data ? <Loading error={error} /> : (
                <>
                    <div className="cc-tabs">
                        {data.map((f, i) => (
                            <button key={f.path} type="button" data-active={i === current ? '' : undefined} onClick={() => setCurrent(i)} title={f.path}>
                                {f.scope}{!f.exists && <span className="cc-dim"> · novo</span>}
                            </button>
                        ))}
                    </div>
                    <div className="cc-row-sub" style={{ marginBottom: 6 }}>{file?.path}</div>
                    <textarea className="cc-editor" value={draft ?? ''} onChange={(e) => setDraft(e.target.value)} spellCheck={false} />
                </>
            )}
        </Panel>
    );
}

export function SessionsPanel({ rpc, onClose }) {
    const { data, error } = useRpc(rpc, 'list_sessions');
    const [busy, setBusy] = useState(null);
    const resume = (id) => {
        setBusy(id);
        rpc('resume_session', { sessionId: id }).then(onClose).catch(() => setBusy(null));
    };
    return (
        <Panel title="Retomar sessão" onClose={onClose}>
            {!data ? <Loading error={error} /> : data.length === 0 ? <div className="cc-panel-empty">Nenhuma sessão anterior</div> : (
                <div className="cc-list">
                    {data.map((s) => (
                        <button key={s.id} type="button" className="cc-row cc-row-btn" disabled={s.current || busy} onClick={() => resume(s.id)}>
                            <span className="cc-row-main">
                                <span className="cc-ellipsis">{s.title}</span>
                                <span className="cc-row-sub">{timeAgo(s.modified)}{s.branch ? ` · ${s.branch}` : ''}{s.current ? ' · atual' : ''}</span>
                            </span>
                            {busy === s.id && <span className="cc-dim">abrindo…</span>}
                        </button>
                    ))}
                </div>
            )}
        </Panel>
    );
}

export function RewindPanel({ items, rpc, onClose, target }) {
    const users = useMemo(() => items.filter((i) => i.kind === 'user' && i.uuid).reverse(), [items]);
    const [pick, setPick] = useState(target ?? null);
    const [busy, setBusy] = useState(false);
    const run = (files, conversation) => {
        setBusy(true);
        rpc('rewind', { uuid: pick.uuid, files, conversation }).then(onClose).catch(() => setBusy(false));
    };
    return (
        <Panel title="Rewind" onClose={onClose}>
            {pick ? (
                <div className="cc-rewind">
                    <div className="cc-row-sub">Voltar pra antes de:</div>
                    <div className="cc-quote">{pick.text || '(anexo)'}</div>
                    <div className="cc-choices">
                        <button type="button" className="cc-choice" disabled={busy} onClick={() => run(true, true)}><kbd>1</kbd> Restaurar código e conversa</button>
                        <button type="button" className="cc-choice" disabled={busy} onClick={() => run(false, true)}><kbd>2</kbd> Restaurar só a conversa</button>
                        <button type="button" className="cc-choice" disabled={busy} onClick={() => run(true, false)}><kbd>3</kbd> Restaurar só o código</button>
                        <button type="button" className="cc-choice" disabled={busy} onClick={() => setPick(null)}><kbd>4</kbd> Escolher outra mensagem</button>
                    </div>
                </div>
            ) : users.length === 0 ? <div className="cc-panel-empty">Nenhuma mensagem ainda</div> : (
                <div className="cc-list">
                    {users.map((u) => (
                        <button key={u.uuid} type="button" className="cc-row cc-row-btn" onClick={() => setPick(u)}>
                            <span className="cc-row-main cc-ellipsis">{u.text || '(anexo)'}</span>
                        </button>
                    ))}
                </div>
            )}
        </Panel>
    );
}

export function ExportPanel({ items, onClose }) {
    const text = useMemo(() => exportText(items), [items]);
    const [copied, setCopied] = useState(false);
    const download = () => {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([text], { type: 'text/markdown' }));
        a.download = `sessao-${new Date().toISOString().slice(0, 16).replace(/[:T]/g, '-')}.md`;
        a.click();
        URL.revokeObjectURL(a.href);
    };
    return (
        <Panel
            title="Exportar sessão"
            onClose={onClose}
            actions={
                <>
                    <button type="button" className="btn btn-secondary btn-xs" onClick={() => navigator.clipboard?.writeText(text).then(() => setCopied(true))}><IconCopy size={13} /> {copied ? 'Copiado' : 'Copiar'}</button>
                    <button type="button" className="btn btn-primary btn-xs" onClick={download}>Salvar .md</button>
                </>
            }
        >
            <pre className="cc-export">{text}</pre>
        </Panel>
    );
}

function exportText(items) {
    const out = [];
    for (const item of items) {
        if (item.kind === 'user') out.push(`## Você\n\n${item.text}`);
        if (item.kind === 'note') out.push(`> ${item.text}`);
        if (item.kind === 'assistant') {
            const parts = [];
            for (const b of item.blocks) {
                if (b.type === 'text' && b.text?.trim()) parts.push(b.text);
                if (b.type === 'tool') parts.push(`- ${b.tool.name}: ${JSON.stringify(b.tool.input).slice(0, 200)}`);
            }
            if (parts.length) out.push(`## Claude\n\n${parts.join('\n\n')}`);
        }
    }
    return out.join('\n\n');
}

export function CommandsPanel({ state, onClose, onPick }) {
    const [q, setQ] = useState('');
    const list = (state?.commands ?? []).filter((c) => !q || c.name.includes(q.toLowerCase()) || c.description?.toLowerCase().includes(q.toLowerCase()));
    return (
        <Panel title="Comandos" onClose={onClose}>
            <input className="cc-field" autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Filtrar…" style={{ marginBottom: 8 }} />
            <div className="cc-list">
                {list.map((c) => (
                    <button key={c.name} type="button" className="cc-row cc-row-btn" onClick={() => onPick(c)}>
                        <code className="cc-cmd">/{c.name}</code>
                        <span className="cc-row-main cc-row-sub cc-ellipsis">{c.description}</span>
                    </button>
                ))}
            </div>
        </Panel>
    );
}

/** Conta do Claude do projeto — o sistema de contas do Cockpit (projects.claude-account). */
export function CockpitAccountPanel({ project, accounts, current, onClose, onSwitched }) {
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState(null);
    const [confirm, setConfirm] = useState(null);

    if (!project || !accounts?.length) {
        return (
            <Panel title="Trocar conta" onClose={onClose}>
                <div className="cc-panel-empty">
                    <a href={route('settings.index')}>Gerenciar contas</a>
                </div>
            </Panel>
        );
    }

    const assign = async (accountId, force = false) => {
        setBusy(accountId);
        setError(null);
        try {
            const res = await fetch(route('projects.claude-account', project.id), {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrfHeader() },
                body: JSON.stringify({ account_id: accountId, force }),
            });
            const json = await res.json().catch(() => ({}));
            if (res.status === 409) return setConfirm(accountId);
            if (!res.ok) throw new Error(json.message ?? `HTTP ${res.status}`);
            router.reload({ only: ['claudeAccount'] });
            if (json.result === 'switched') onSwitched?.();
            onClose();
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(null);
        }
    };

    return (
        <Panel title="Trocar conta" onClose={onClose}>
            {error && <div className="cc-panel-empty" data-error="">{error}</div>}
            {confirm !== null ? (
                <div className="cc-choices">
                    <div className="cc-row-sub">O Claude está respondendo. Trocar mesmo assim?</div>
                    <button type="button" className="cc-choice" onClick={() => assign(confirm, true)}><kbd>1</kbd> Trocar agora</button>
                    <button type="button" className="cc-choice" onClick={() => setConfirm(null)}><kbd>2</kbd> Cancelar</button>
                </div>
            ) : (
                <div className="cc-list">
                    <button type="button" className="cc-row cc-row-btn" disabled={busy !== null} onClick={() => assign(null)}>
                        <span className="cc-radio" data-on={!current?.fixed_id ? '' : undefined} />
                        <span className="cc-row-main">Principal <span className="cc-row-sub">segue a conta padrão</span></span>
                    </button>
                    {accounts.map((a) => (
                        <button key={a.id} type="button" className="cc-row cc-row-btn" disabled={busy !== null} onClick={() => assign(a.id)}>
                            <span className="cc-radio" data-on={current?.fixed_id === a.id ? '' : undefined} />
                            <span className="cc-row-main">{a.name}{a.email && <span className="cc-row-sub">{a.email}</span>}</span>
                        </button>
                    ))}
                    <a className="cc-row cc-row-btn cc-link" href={route('settings.index')}>Gerenciar contas…</a>
                </div>
            )}
        </Panel>
    );
}

function timeAgo(ms) {
    if (!ms) return '';
    const s = Math.floor((Date.now() - ms) / 1000);
    if (s < 60) return 'agora';
    if (s < 3600) return `${Math.floor(s / 60)} min atrás`;
    if (s < 86400) return `${Math.floor(s / 3600)} h atrás`;
    return new Date(ms).toLocaleDateString('pt-BR');
}

export function CodexMcpPanel({ rpc, onClose }) {
    const { data, error, reload, setData, setError } = useRpc(rpc, 'mcp_status');
    const cockpit = data?.servers.find((server) => server.name === 'cockpit');
    const refresh = () => {
        setData(null);
        setError(null);
        reload();
    };
    const statuses = {
        connected: 'Conectado', starting: 'Iniciando', failed: 'Falha na conexão',
        authenticationRequired: 'Autenticação necessária', disabled: 'Desativado',
        cancelled: 'Cancelado', notStarted: 'Aguardando início', unknown: 'Estado desconhecido',
    };
    return (
        <Panel title="Servidores MCP" onClose={onClose} actions={
            <button className="btn btn-secondary btn-xs" disabled={!data && !error} onClick={refresh}>Atualizar</button>
        }>
            {!data ? <Loading error={error} /> : (
                <div className="cc-list">
                    <div className="cc-row">
                        <div className="cc-row-main">
                            <span>Preview</span>
                            <span className="cc-row-sub">
                                {!cockpit ? 'O servidor cockpit não está registrado nesta sessão.'
                                    : cockpit.tools.some((tool) => tool.startsWith('android_')) ? 'Projeto Android. Use as ferramentas android_*.'
                                    : !cockpit.tools.includes('preview_snapshot') ? 'Ferramentas de Preview indisponíveis. Confira o servidor cockpit e atualize.'
                                    : data.connected ? 'Ferramentas disponíveis e navegador conectado.'
                                    : 'Ferramentas disponíveis. Abra o Preview deste projeto no navegador para conectar.'}
                            </span>
                        </div>
                    </div>
                    {data.servers.map((server) => (
                        <details key={server.name} className="cc-row-main">
                            <summary>{server.name} · {statuses[server.status] ?? server.status} · {server.tools.length} ferramentas</summary>
                            {server.error && <div className="cc-row-sub">{server.error}</div>}
                            {server.tools.map((tool) => <div className="cc-row-sub" key={tool}>{tool}</div>)}
                        </details>
                    ))}
                </div>
            )}
        </Panel>
    );
}
