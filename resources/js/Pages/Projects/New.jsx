import Spinner from '@/Components/Spinner';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { getJson } from '@/lib/http';
import { useEffect, useMemo, useState } from 'react';

// Banco: serviços de banco do Cockpit + SQLite + manter o .env.
function databaseOptions(services) {
    return [
        ...(services.database ?? []).map((s) => ({ value: String(s.id), label: s.name, hint: `${s.label} ${s.version}`, service: true })),
        { value: 'sqlite', label: 'SQLite', hint: 'arquivo local' },
        { value: 'none', label: 'Manter .env', hint: 'não mexe no banco' },
    ];
}

const STATUS_TAG = {
    pending: 'tag tag-neutral',
    running: 'tag tag-accent',
    succeeded: 'tag tag-outline',
    failed: 'tag tag-neutral',
};

const STATUS_LABEL = { pending: 'Na fila', running: 'Criando', succeeded: 'Pronto', failed: 'Falhou' };

// Campo com erro → seção do accordion que precisa abrir pra mostrar.
const ERROR_SECTION = {
    template: 'origem', repository: 'origem', branch: 'origem',
    name: 'identidade', folder: 'identidade',
    database: 'banco', migrate: 'banco', redis: 'banco', mail: 'banco',
    github_create: 'github', github_owner: 'github', github_private: 'github',
    compose_file: 'docker', web_service: 'docker', web_port: 'docker',
    node_kind: 'docker', node_version: 'docker', node_install: 'docker', node_command: 'docker', node_port: 'docker',
};

// GET JSON; rejeita com { message } quando o backend devolve erro.
function lastRepoName(repo) {
    return repo.replace(/\.git$/, '').split(/[/:]/).pop() ?? '';
}

function slugify(value) {
    return value
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9_-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 50);
}

function FieldError({ message }) {
    if (!message) return null;
    return <p className="form-error">{message}</p>;
}

function SourceTabs({ value, onChange }) {
    const tabs = [
        { value: 'github', label: 'Clonar do GitHub' },
        { value: 'ai', label: 'Com IA' },
        { value: 'template', label: 'A partir de template' },
    ];

    return (
        <div className="segmented" role="tablist" style={{ marginBottom: '14px' }}>
            {tabs.map((tab) => (
                <button
                    key={tab.value}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.value}
                    className="segmented-item"
                    data-active={value === tab.value}
                    onClick={() => onChange(tab.value)}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

function TemplatePicker({ templates, value, onChange }) {
    return (
        <div className="option-grid">
            {templates.map((template) => {
                const active = value === template.slug;

                return (
                    <button
                        key={template.slug}
                        type="button"
                        className="option-card"
                        data-active={active}
                        onClick={() => onChange(template.slug)}
                    >
                        <span className="option-card-title">
                            {template.name}
                            <span className="radio-mark" />
                        </span>
                    </button>
                );
            })}
        </div>
    );
}

const ACCOUNT_KEY = 'cockpit.newProject.githubAccount';

// Conta do filtro guardada por navegador; inválida/ausente → a padrão.
function initialAccount(accounts) {
    let saved = null;
    try {
        saved = window.localStorage.getItem(ACCOUNT_KEY);
    } catch {
        // sem storage (aba privada, bloqueado): segue com a padrão
    }
    if (saved === 'all') return 'all';
    const found = accounts.find((a) => String(a.id) === saved);
    return (found ?? accounts.find((a) => a.is_default) ?? accounts[0])?.id ?? 'all';
}

function RepoPicker({ connected, accounts = [], value, onPick, branch, onBranch, error }) {
    const multi = accounts.length > 1;
    const [account, setAccount] = useState(() => (multi ? initialAccount(accounts) : 'all'));
    const [cache, setCache] = useState({}); // conta → repos
    const [loadError, setLoadError] = useState(null);
    const [query, setQuery] = useState('');
    const [branches, setBranches] = useState([]);
    const repos = cache[account] ?? null;

    useEffect(() => {
        if (!connected || cache[account]) return;
        setLoadError(null);
        getJson(route('github.repositories', account === 'all' ? {} : { account }))
            .then((data) => setCache((c) => ({ ...c, [account]: data.repositories })))
            .catch((e) => setLoadError(e.message || 'Falha ao listar repositórios.'));
    }, [connected, account]);

    const chooseAccount = (id) => {
        setAccount(id);
        try {
            window.localStorage.setItem(ACCOUNT_KEY, String(id));
        } catch {
            // sem storage: o filtro só não fica lembrado
        }
    };

    useEffect(() => {
        setBranches([]);
        if (!value || !connected) return;
        const timer = setTimeout(() => {
            getJson(route('github.branches', { repository: value }))
                .then((data) => setBranches(data.branches ?? []))
                .catch(() => setBranches([]));
        }, 400);
        return () => clearTimeout(timer);
    }, [value, connected]);

    const filtered = useMemo(() => {
        if (!repos) return [];
        const q = query.trim().toLowerCase();
        return (q ? repos.filter((r) => r.full_name.toLowerCase().includes(q)) : repos).slice(0, 50);
    }, [repos, query]);

    return (
        <div className="stack" style={{ gap: '14px' }}>
            {connected && (
                <div className="field">
                    <label>Seus repositórios</label>
                    {multi && (
                        <div className="segmented" role="tablist" style={{ alignSelf: 'flex-start', marginBottom: '6px' }}>
                            {accounts.map((a) => (
                                <button key={a.id} type="button" className="segmented-item" data-active={account === a.id} onClick={() => chooseAccount(a.id)}>
                                    @{a.login}
                                </button>
                            ))}
                            <button type="button" className="segmented-item" data-active={account === 'all'} onClick={() => chooseAccount('all')}>Todas</button>
                        </div>
                    )}
                    <input className="input" placeholder="Buscar nos seus repositórios…" value={query} onChange={(e) => setQuery(e.target.value)} />
                    {loadError && <FieldError message={loadError} />}
                    <div className="list-picker">
                        {!repos && !loadError && <div style={{ padding: '14px', display: 'flex', justifyContent: 'center' }}><Spinner /></div>}
                        {filtered.map((repo) => (
                            <button
                                key={repo.full_name}
                                type="button"
                                className="list-picker-item"
                                data-active={value === repo.full_name}
                                onClick={() => onPick(repo.full_name, repo.default_branch, multi ? (account === 'all' ? repo.account_id : account) : null)}
                            >
                                <span className="row" style={{ fontSize: '13.5px' }}>
                                    <span className="truncate-1">{repo.full_name}</span>
                                    {repo.private && <span className="tag tag-neutral" style={{ padding: '1px 6px' }}>privado</span>}
                                    {multi && account === 'all' && repo.account && <span className="tag tag-neutral" style={{ padding: '1px 6px' }}>@{repo.account}</span>}
                                </span>
                                {repo.description && <span className="muted truncate-1" style={{ fontSize: '12px' }}>{repo.description}</span>}
                            </button>
                        ))}
                        {repos && filtered.length === 0 && <p className="muted" style={{ fontSize: '13px', margin: '10px 12px' }}>Nada encontrado.</p>}
                    </div>
                </div>
            )}

            <div className="form-grid" style={{ gridTemplateColumns: 'minmax(0, 2fr) minmax(180px, 1fr)' }}>
                <div className="field">
                    <label>Repositório (owner/repo ou URL)</label>
                    <input
                        className="input mono" placeholder="owner/repo ou https://github.com/owner/repo"
                        value={value} onChange={(e) => onPick(e.target.value, null)}
                    />
                    <FieldError message={error} />
                </div>
                <div className="field">
                    <label>Branch</label>
                    {branches.length > 0 ? (
                        <select className="input" value={branch ?? ''} onChange={(e) => onBranch(e.target.value)}>
                            <option value="">Padrão do repositório</option>
                            {branches.map((b) => <option key={b} value={b}>{b}</option>)}
                        </select>
                    ) : (
                        <input className="input mono" placeholder="padrão do repositório" value={branch ?? ''} onChange={(e) => onBranch(e.target.value)} />
                    )}
                </div>
            </div>

            {!connected && (
                <div className="callout callout-warn" style={{ fontSize: '12.5px' }}>
                    <span className="callout-body">
                        GitHub não conectado — só repositórios públicos.{' '}
                        <Link href={route('integrations.index')}>Conectar em Integrações</Link> pra listar e clonar os privados.
                    </span>
                </div>
            )}
        </div>
    );
}

// Resultado do inspect pra um arquivo → campos do formulário.
// env: { serviço: { KEY: valor } } → { serviço: [{ key, value }] }.
function composeFields(file) {
    return {
        runtime: file ? 'compose' : '',
        compose_file: file?.file ?? '',
        web_service: file?.web ?? '',
        web_port: file?.port ?? '',
        env: Object.fromEntries(
            Object.entries(file?.env ?? {}).map(([service, vars]) => [
                service,
                Object.entries(vars).map(([key, value]) => ({ key, value })),
            ]),
        ),
    };
}

// Preset do NodeStack (inspect) → campos do formulário.
function nodeFields(node) {
    return {
        runtime: 'node',
        compose_file: '',
        web_service: '',
        web_port: '',
        node_kind: node.kind,
        node_version: node.node ?? '',
        node_install: node.install,
        node_command: node.command,
        node_port: node.port,
        env: Object.keys(node.env ?? {}).length
            ? { web: Object.entries(node.env).map(([key, value]) => ({ key, value })) }
            : {},
    };
}

// Android nativo (inspect.android): o provisionador detecta de novo no clone.
function androidFields() {
    return { runtime: 'android', compose_file: '', web_service: '', web_port: '', env: {} };
}

function NodeFields({ data, setData, errors, host, env, setEnv }) {
    const isStatic = data.node_kind === 'static';
    const rows = env.web ?? [];

    return (
        <>
            {!isStatic && (
                <>
                    <div className="form-grid" style={{ gridTemplateColumns: 'minmax(90px, 1fr) minmax(0, 4fr)' }}>
                        <div className="field">
                            <label>Node</label>
                            <input className="input mono" type="number" value={data.node_version} onChange={(e) => setData('node_version', e.target.value)} />
                            <FieldError message={errors.node_version} />
                        </div>
                        <div className="field">
                            <label>Instalar</label>
                            <input className="input mono" value={data.node_install} placeholder="npm ci" onChange={(e) => setData('node_install', e.target.value)} />
                            <FieldError message={errors.node_install} />
                        </div>
                    </div>
                    <div className="form-grid" style={{ gridTemplateColumns: 'minmax(0, 4fr) minmax(90px, 1fr)' }}>
                        <div className="field">
                            <label>Rodar</label>
                            <input className="input mono" value={data.node_command} onChange={(e) => setData('node_command', e.target.value)} />
                            <FieldError message={errors.node_command} />
                        </div>
                        <div className="field">
                            <label>Porta interna</label>
                            <input className="input mono" type="number" value={data.node_port} onChange={(e) => setData('node_port', e.target.value)} />
                            <FieldError message={errors.node_port} />
                        </div>
                    </div>
                </>
            )}
            <p className="form-hint" style={{ margin: '-6px 0 0' }}>
                <span className="mono">http://{host}</span> → {isStatic ? 'nginx' : `node:${data.node_version || '…'}`}:{data.node_port || '…'}
            </p>
            {!isStatic && (
                <div className="field">
                    <label>Variáveis</label>
                    <div className="stack" style={{ gap: '6px' }}>
                        {rows.map((row, i) => (
                            <div key={i} className="form-grid" style={{ gridTemplateColumns: 'minmax(0, 1fr) minmax(0, 2fr) auto', gap: '6px' }}>
                                <input className="input mono" value={row.key} placeholder="NOME" onChange={(e) => setEnv('web', rows.map((r, j) => (j === i ? { ...r, key: e.target.value } : r)))} />
                                <input className="input mono" value={row.value} placeholder="valor" onChange={(e) => setEnv('web', rows.map((r, j) => (j === i ? { ...r, value: e.target.value } : r)))} />
                                <button type="button" className="btn btn-ghost-danger btn-sm" title="Remover" onClick={() => setEnv('web', rows.filter((_, j) => j !== i))}>×</button>
                            </div>
                        ))}
                        <button type="button" className="btn btn-ghost btn-xs" style={{ alignSelf: 'flex-start' }} onClick={() => setEnv('web', [...rows, { key: '', value: '' }])}>
                            + variável
                        </button>
                        {Object.keys(errors).some((k) => k.startsWith('env.')) && <FieldError message="Confira os nomes das variáveis (letras, números e _)." />}
                    </div>
                </div>
            )}
        </>
    );
}

function ComposeSection({ inspect, data, setData, errors, host }) {
    const [addTo, setAddTo] = useState('');

    if (inspect.loading) {
        return <div className="row muted" style={{ gap: '8px', fontSize: '13px' }}><Spinner /> Analisando o repositório…</div>;
    }
    if (inspect.error) {
        return <div className="callout callout-danger" style={{ fontSize: '12.5px' }}><span className="callout-body">{inspect.error}</span></div>;
    }
    if (!inspect.data) {
        return <p className="muted" style={{ fontSize: '13px', margin: 0 }}>Escolha um repositório pra ver o que ele traz.</p>;
    }
    if (inspect.data.laravel) {
        return <p className="muted" style={{ fontSize: '13px', margin: 0 }}>Laravel detectado — Docker, banco e Vite no padrão do Cockpit (seção Banco de dados).</p>;
    }
    const android = inspect.data.android;
    if (android) {
        return (
            <p className="muted" style={{ fontSize: '13px', margin: 0 }}>
                {android.label} · módulo <span className="mono">{android.module}</span> · JDK {android.jdk} · emulador no preview
            </p>
        );
    }
    const node = inspect.data.node;
    if (inspect.data.files.length === 0 && !node) {
        return (
            <div className="callout callout-warn" style={{ fontSize: '12.5px' }}>
                <span className="callout-body">Nenhum docker compose na raiz — o projeto só vai ser registrado, sem subir containers.</span>
            </div>
        );
    }

    const isNode = data.runtime === 'node';
    const file = isNode ? null : inspect.data.files.find((f) => f.file === data.compose_file);
    const services = file?.services ?? [];
    const env = data.env ?? {};

    function setEnv(service, rows) {
        const next = { ...env, [service]: rows };
        if (rows.length === 0) delete next[service];
        setData('env', next);
    }

    function pickWeb(name) {
        const service = services.find((s) => s.name === name);
        const ports = service?.ports.map((p) => p.target) ?? [];
        setData((current) => ({ ...current, web_service: name, web_port: ports.includes(80) ? 80 : (ports[0] ?? current.web_port) }));
    }

    const envServices = Object.keys(env);
    const addable = services.filter((s) => !s.profiles.length && !envServices.includes(s.name));

    return (
        <div className="stack" style={{ gap: '14px' }}>
            <div className="form-grid" style={{ gridTemplateColumns: 'minmax(0, 1fr)' }}>
                <div className="field">
                    <label>Como rodar</label>
                    <select
                        className="input mono" value={isNode ? '' : data.compose_file}
                        onChange={(e) => setData((current) => ({
                            ...current,
                            ...(e.target.value === '' ? nodeFields(node) : composeFields(inspect.data.files.find((f) => f.file === e.target.value))),
                        }))}
                    >
                        {node && <option value="">{node.label} (sem compose do repo)</option>}
                        {inspect.data.files.map((f) => <option key={f.file} value={f.file}>{f.file}{f.error ? ' (erro)' : ''}</option>)}
                    </select>
                    {file?.error && <FieldError message={file.error} />}
                    <FieldError message={errors.compose_file} />
                </div>
            </div>

            {isNode && <NodeFields data={data} setData={setData} errors={errors} host={host} env={env} setEnv={setEnv} />}

            {services.length > 0 && (
                <>
                    <div className="form-grid" style={{ gridTemplateColumns: 'minmax(0, 2fr) minmax(120px, 1fr)' }}>
                        <div className="field">
                            <label>Serviço de entrada</label>
                            <select className="input mono" value={data.web_service} onChange={(e) => pickWeb(e.target.value)}>
                                {!data.web_service && <option value="">escolha…</option>}
                                {services.map((s) => (
                                    <option key={s.name} value={s.name}>
                                        {s.name}{s.ports.length ? ` · ${s.ports.map((p) => p.target).join(', ')}` : ''}{s.profiles.length ? ` · profile ${s.profiles.join(', ')}` : ''}
                                    </option>
                                ))}
                            </select>
                            <FieldError message={errors.web_service} />
                        </div>
                        <div className="field">
                            <label>Porta interna</label>
                            <input className="input mono" type="number" value={data.web_port} onChange={(e) => setData('web_port', e.target.value)} />
                            <FieldError message={errors.web_port} />
                        </div>
                    </div>
                    <p className="form-hint" style={{ margin: '-6px 0 0' }}>
                        <span className="mono">http://{host}</span> → {data.web_service || '…'}:{data.web_port || '…'}
                    </p>

                    <div className="field">
                        <label>Variáveis locais</label>
                        <p className="form-hint" style={{ margin: '0 0 6px' }}>
                            <span className="mono">{'{host}'}</span> = <span className="mono">{host}</span>
                        </p>
                        <div className="stack" style={{ gap: '10px' }}>
                            {envServices.map((service) => (
                                <div key={service} className="stack" style={{ gap: '6px' }}>
                                    <span className="tag tag-neutral mono" style={{ alignSelf: 'flex-start' }}>{service}</span>
                                    {env[service].map((row, i) => (
                                        <div key={i} className="form-grid" style={{ gridTemplateColumns: 'minmax(0, 1fr) minmax(0, 2fr) auto', gap: '6px' }}>
                                            <input
                                                className="input mono" value={row.key} placeholder="NOME"
                                                onChange={(e) => setEnv(service, env[service].map((r, j) => (j === i ? { ...r, key: e.target.value } : r)))}
                                            />
                                            <input
                                                className="input mono" value={row.value} placeholder="valor"
                                                onChange={(e) => setEnv(service, env[service].map((r, j) => (j === i ? { ...r, value: e.target.value } : r)))}
                                            />
                                            <button type="button" className="btn btn-ghost-danger btn-sm" title="Remover" onClick={() => setEnv(service, env[service].filter((_, j) => j !== i))}>×</button>
                                        </div>
                                    ))}
                                    <button type="button" className="btn btn-ghost btn-xs" style={{ alignSelf: 'flex-start' }} onClick={() => setEnv(service, [...env[service], { key: '', value: '' }])}>
                                        + variável em {service}
                                    </button>
                                </div>
                            ))}
                            {addable.length > 0 && (
                                <div className="row" style={{ gap: '6px' }}>
                                    <select className="input mono" style={{ maxWidth: '220px' }} value={addTo} onChange={(e) => setAddTo(e.target.value)}>
                                        <option value="">outro serviço…</option>
                                        {addable.map((s) => <option key={s.name} value={s.name}>{s.name}</option>)}
                                    </select>
                                    <button type="button" className="btn btn-secondary btn-sm" disabled={!addTo} onClick={() => { setEnv(addTo, [{ key: '', value: '' }]); setAddTo(''); }}>
                                        Adicionar
                                    </button>
                                </div>
                            )}
                            {Object.keys(errors).some((k) => k.startsWith('env.')) && <FieldError message="Confira os nomes das variáveis (letras, números e _)." />}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}

// "Com IA": serviços do Cockpit que o Claude deve usar (nenhum = ele decide).
function AiServices({ services, value, onChange }) {
    const all = [...(services.database ?? []), ...(services.cache ?? []), ...(services.mail ?? [])];
    const toggle = (id) => onChange(value.includes(id) ? value.filter((v) => v !== id) : [...value, id]);

    return (
        <div className="field">
            <label>Serviços</label>
            <div className="row" style={{ gap: '14px', flexWrap: 'wrap' }}>
                {all.map((s) => (
                    <label key={s.id} className="check">
                        <input type="checkbox" checked={value.includes(s.id)} onChange={() => toggle(s.id)} />
                        {s.name} <span className="muted">({s.label})</span>
                    </label>
                ))}
            </div>
            <p className="form-hint" style={{ margin: '6px 0 0' }}>
                {value.length ? `${value.length} escolhido${value.length > 1 ? 's' : ''}` : 'Nenhum marcado: o Claude decide'}
                {' · '}<Link href={route('services.index')}>Instalar serviços</Link>
            </p>
        </div>
    );
}

function SectionTitle({ step, title, summary }) {
    return (
        <>
            <span className="step-badge">{step}</span>
            <span>{title}</span>
            {summary && <span className="acc-summary">{summary}</span>}
        </>
    );
}

function ServiceSelect({ label, options = [], value, onChange, error }) {
    return (
        <div className="field">
            <label>{label}</label>
            <select className="input" value={value} onChange={(e) => onChange(e.target.value)}>
                <option value="">Nenhum</option>
                {options.map((s) => <option key={s.id} value={String(s.id)}>{s.name} ({s.label})</option>)}
            </select>
            <FieldError message={error} />
        </div>
    );
}

export default function New({ templates, projectsDir, githubConnected, githubAccounts = [], recent, services = {} }) {
    const databases = databaseOptions(services);
    const { data, setData, post, processing, errors } = useForm({
        source: 'github',
        template: templates[0]?.slug ?? '',
        repository: '',
        branch: '',
        name: '',
        folder: '',
        database: databases[0].value,
        redis: services.cache?.[0] ? String(services.cache[0].id) : '',
        mail: services.mail?.[0] ? String(services.mail[0].id) : '',
        migrate: true,
        github_account: null, // conta do filtro de repos (null = a que enxerga o repo)
        github_create: false,
        github_owner: '',
        github_private: true,
        compose_file: '',
        web_service: '',
        web_port: '',
        env: {},
        runtime: '',
        node_kind: '',
        node_version: '',
        node_install: '',
        node_command: '',
        node_port: '',
        claude: true,
        prompt: '',
        ai_services: [],
    });
    const [folderTouched, setFolderTouched] = useState(false);
    const [inspect, setInspect] = useState({ loading: false, error: null, data: null });

    // Repo + branch escolhidos → clone raso no backend pra saber se é
    // Laravel ou o que o compose traz (arquivos, entrada, variáveis).
    useEffect(() => {
        if (data.source !== 'github' || !data.repository.trim()) {
            setInspect({ loading: false, error: null, data: null });
            return;
        }
        // Repo/branch trocou: aborta a requisição velha (resposta dela não sobrescreve).
        const controller = new AbortController();
        const cancelled = () => controller.signal.aborted;
        const timer = setTimeout(() => {
            setInspect({ loading: true, error: null, data: null });
            setData((current) => ({ ...current, ...composeFields(null) }));
            getJson(route('github.inspect', { repository: data.repository.trim(), branch: data.branch || undefined }), { signal: controller.signal })
                .then((result) => {
                    if (cancelled()) return;
                    setInspect({ loading: false, error: null, data: result });
                    // Sem compose (ou só de produção) e com package.json/index.html:
                    // Node direto. Com compose: o compose do repo primeiro.
                    const first = result.laravel ? null : result.files.find((f) => !f.error && f.web && f.port);
                    const fields = result.android ? androidFields()
                        : !first && result.node && !result.laravel ? nodeFields(result.node)
                        : composeFields(first ?? (result.laravel ? null : result.files[0]));
                    setData((current) => ({ ...current, ...fields, database: result.laravel ? current.database : 'none' }));
                })
                .catch((e) => { if (!cancelled()) setInspect({ loading: false, error: e.message || 'Falha ao analisar o repositório.', data: null }); });
        }, 700);
        return () => { controller.abort(); clearTimeout(timer); };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.source, data.repository, data.branch]);
    const [owners, setOwners] = useState([]);
    const [openSections, setOpenSections] = useState(['origem', 'identidade', 'docker', 'banco']);

    useEffect(() => {
        if (!folderTouched) setData('folder', slugify(data.name));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.name]);

    useEffect(() => {
        if (!data.github_create || owners.length || !githubConnected) return;
        getJson(route('github.owners')).then((res) => {
            setOwners(res.owners);
            if (!data.github_owner && res.owners[0]) setData('github_owner', res.owners[0]);
        }).catch(() => setOwners([]));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data.github_create]);

    // Erro de validação numa seção fechada não pode ficar escondido.
    useEffect(() => {
        const withErrors = Object.keys(errors).map((key) => (key.startsWith('env.') ? 'docker' : ERROR_SECTION[key])).filter(Boolean);
        if (withErrors.length) setOpenSections((current) => [...new Set([...current, ...withErrors])]);
    }, [errors]);

    // account: conta do GitHub de onde o repo foi escolhido; digitado à mão = null.
    function pickRepo(fullName, defaultBranch, account = null) {
        const repoName = lastRepoName(fullName);
        setData((current) => ({
            ...current,
            repository: fullName,
            github_account: account,
            branch: defaultBranch ?? current.branch,
            name: !current.name || current.name === lastRepoName(current.repository) ? repoName : current.name,
        }));
    }

    function submit(e) {
        e.preventDefault();
        post(route('projects.new.store'));
    }

    const template = templates.find((t) => t.slug === data.template);
    const database = databases.find((db) => db.value === data.database);
    const picked = (kind, id) => (services[kind] ?? []).find((s) => String(s.id) === id)?.name;
    const servicesSummary = [database?.label, picked('cache', data.redis), picked('mail', data.mail)].filter(Boolean).join(' · ');
    // GitHub não-Laravel: seção Docker no lugar da de banco (o banco é o
    // do próprio compose).
    const genericCompose = data.source === 'github' && inspect.data && !inspect.data.laravel;
    // Claude configura: o formulário de Docker/serviços some — a tentativa
    // automática usa o detectado e os serviços padrão, o Claude ajusta.
    const byClaude = data.source === 'github' && data.claude;
    const canSubmit = data.name.trim() && data.folder.trim()
        && (data.source === 'ai' ? data.prompt.trim() : data.source === 'template' ? data.template : data.repository.trim() && !inspect.loading)
        && (byClaude || !genericCompose || data.runtime === 'android' || (data.runtime === 'node'
            ? data.node_port && (data.node_kind === 'static' || data.node_command.trim())
            : !data.compose_file || (data.web_service && data.web_port)));
    const dockerSummary = byClaude ? 'Claude configura'
        : inspect.loading ? 'analisando…'
        : inspect.data?.laravel ? 'Laravel'
            : data.runtime === 'android' ? (inspect.data?.android?.label ?? 'Android nativo')
            : data.runtime === 'node' ? `${inspect.data?.node?.label ?? 'Node'} · ${data.node_port || '…'}`
            : data.compose_file ? `${data.compose_file} · ${data.web_service || '…'}:${data.web_port || '…'}`
                : inspect.data ? 'sem compose' : null;

    const originSummary = data.source === 'ai'
        ? (data.prompt.trim() ? data.prompt.trim().slice(0, 60) : 'descreva o projeto')
        : data.source === 'template'
        ? template?.name
        : data.repository.trim() ? `${data.repository}${data.branch ? ` @ ${data.branch}` : ''}` : 'escolha um repositório';
    const githubSummary = data.github_create
        ? `${data.github_owner || '…'}/${data.folder || '…'}${data.github_private ? ' · privado' : ''}`
        : 'não criar';

    return (
        <AuthenticatedLayout>
            <Head title="Novo espaço" />

            <form onSubmit={submit} className="page page-narrow">
                <header className="page-header" style={{ marginBottom: '20px' }}>
                    <div>
                        <Link href={route('dashboard')} className="back-link">← Espaços</Link>
                        <h1 className="page-title">Novo espaço</h1>
                        <p className="page-subtitle">
                            Cria a pasta, Docker no padrão (override + Traefik), banco na infra compartilhada, instala tudo e já registra no Cockpit.
                        </p>
                    </div>
                </header>

                <Accordion type="multiple" variant="bordered" value={openSections} onValueChange={setOpenSections}>
                    <AccordionItem value="origem">
                        <AccordionTrigger>
                            <SectionTitle step={1} title="Origem" summary={originSummary} />
                        </AccordionTrigger>
                        <AccordionContent>
                            <SourceTabs value={data.source} onChange={(source) => setData('source', source)} />
                            {data.source === 'ai' ? (
                                <div className="stack" style={{ gap: '14px' }}>
                                    <div className="field">
                                        <label>O que criar</label>
                                        <textarea
                                            className="input" rows={5} value={data.prompt}
                                            onChange={(e) => setData('prompt', e.target.value)}
                                            placeholder="Ex.: loja com Angular no front, API em FastAPI e Postgres; login e catálogo de produtos"
                                        />
                                        <FieldError message={errors.prompt} />
                                    </div>
                                    <AiServices services={services} value={data.ai_services} onChange={(v) => setData('ai_services', v)} />
                                </div>
                            ) : data.source === 'template' ? (
                                <>
                                    <TemplatePicker templates={templates} value={data.template} onChange={(slug) => setData('template', slug)} />
                                    <FieldError message={errors.template} />
                                </>
                            ) : (
                                <RepoPicker
                                    connected={githubConnected}
                                    accounts={githubAccounts}
                                    value={data.repository}
                                    onPick={pickRepo}
                                    branch={data.branch}
                                    onBranch={(b) => setData('branch', b)}
                                    error={errors.repository}
                                />
                            )}
                        </AccordionContent>
                    </AccordionItem>

                    <AccordionItem value="identidade">
                        <AccordionTrigger>
                            <SectionTitle step={2} title="Nome e pasta" summary={data.folder ? `${data.folder}.localhost` : null} />
                        </AccordionTrigger>
                        <AccordionContent>
                            <div className="form-grid">
                                <div className="field">
                                    <label>Nome do espaço</label>
                                    <input className="input" value={data.name} onChange={(e) => setData('name', e.target.value)} placeholder="Meu app" />
                                    <FieldError message={errors.name} />
                                </div>
                                <div className="field">
                                    <label>Pasta · subdomínio</label>
                                    <div className="input-group">
                                        <span className="input-group-addon mono">{projectsDir}/</span>
                                        <input
                                            className="input mono" value={data.folder}
                                            onChange={(e) => { setFolderTouched(true); setData('folder', e.target.value); }}
                                        />
                                    </div>
                                    {data.folder && !errors.folder && (
                                        <p className="form-hint mono">http://{data.folder}.localhost</p>
                                    )}
                                    <FieldError message={errors.folder} />
                                </div>
                            </div>
                        </AccordionContent>
                    </AccordionItem>

                    {data.source === 'github' && (
                        <AccordionItem value="docker">
                            <AccordionTrigger>
                                <SectionTitle step={3} title="Configuração" summary={dockerSummary} />
                            </AccordionTrigger>
                            <AccordionContent>
                                <div className="stack" style={{ gap: '14px' }}>
                                    <div className="segmented" style={{ alignSelf: 'flex-start' }}>
                                        <button type="button" className="segmented-item" data-active={data.claude} onClick={() => setData('claude', true)}>Claude configura</button>
                                        <button type="button" className="segmented-item" data-active={!data.claude} onClick={() => setData('claude', false)}>Manual</button>
                                    </div>
                                    {!data.claude && (
                                        <ComposeSection
                                            inspect={inspect} data={data} setData={setData} errors={errors}
                                            host={`${data.folder || 'projeto'}.localhost`}
                                        />
                                    )}
                                </div>
                            </AccordionContent>
                        </AccordionItem>
                    )}

                    {!genericCompose && !byClaude && data.source !== 'ai' && !(data.source === 'template' && template?.stack === 'node') && (
                    <AccordionItem value="banco">
                        <AccordionTrigger>
                            <SectionTitle
                                step={data.source === 'github' ? 4 : 3}
                                title="Serviços"
                                summary={`${servicesSummary}${data.migrate ? ' · migrations' : ''}`}
                            />
                        </AccordionTrigger>
                        <AccordionContent>
                            <div className="stack">
                                <div>
                                    <label className="field-label">Banco</label>
                                    <div className="segmented">
                                        {databases.map((db) => (
                                            <button
                                                key={db.value} type="button"
                                                className="segmented-item"
                                                data-active={data.database === db.value}
                                                onClick={() => setData('database', db.value)}
                                                title={db.hint}
                                            >
                                                {db.label}
                                            </button>
                                        ))}
                                    </div>
                                    <p className="form-hint">
                                        {database?.hint}
                                        {database?.service && ` · cria ${(data.folder || 'projeto').replace(/-/g, '_')}`}
                                    </p>
                                    <FieldError message={errors.database} />
                                </div>
                                <div className="grid-2">
                                    <ServiceSelect label="Redis" options={services.cache} value={data.redis} onChange={(v) => setData('redis', v)} error={errors.redis} />
                                    <ServiceSelect label="E-mail" options={services.mail} value={data.mail} onChange={(v) => setData('mail', v)} error={errors.mail} />
                                </div>
                                {!(services.database?.length && services.cache?.length && services.mail?.length) && (
                                    <p className="form-hint" style={{ margin: 0 }}><Link href={route('services.index')}>Instalar serviços</Link></p>
                                )}
                                <label className="check">
                                    <input type="checkbox" checked={data.migrate} onChange={(e) => setData('migrate', e.target.checked)} />
                                    Rodar migrations no fim
                                </label>
                            </div>
                        </AccordionContent>
                    </AccordionItem>
                    )}

                    {(data.source === 'template' || data.source === 'ai') && (
                        <AccordionItem value="github">
                            <AccordionTrigger>
                                <SectionTitle step={data.source === 'ai' || (data.source === 'template' && template?.stack === 'node') ? 3 : 4} title="Repositório no GitHub" summary={githubConnected ? githubSummary : 'GitHub não conectado'} />
                            </AccordionTrigger>
                            <AccordionContent>
                                <div className="stack">
                                    <label className="check" data-disabled={!githubConnected}>
                                        <input
                                            type="checkbox" disabled={!githubConnected}
                                            checked={data.github_create} onChange={(e) => setData('github_create', e.target.checked)}
                                        />
                                        Criar repositório no GitHub e fazer push
                                    </label>
                                    {!githubConnected && (
                                        <p className="form-hint" style={{ margin: 0 }}>
                                            <Link href={route('integrations.index')}>Conecte o GitHub em Integrações</Link> pra habilitar.
                                        </p>
                                    )}
                                    {data.github_create && (
                                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '14px', alignItems: 'end' }}>
                                            <div className="field" style={{ minWidth: '220px' }}>
                                                <label>Dono</label>
                                                <select className="input" value={data.github_owner} onChange={(e) => setData('github_owner', e.target.value)}>
                                                    {owners.length === 0 && <option value="">carregando…</option>}
                                                    {owners.map((o) => <option key={o} value={o}>{o}</option>)}
                                                </select>
                                                <FieldError message={errors.github_owner} />
                                            </div>
                                            <label className="check" style={{ paddingBottom: '9px' }}>
                                                <input type="checkbox" checked={data.github_private} onChange={(e) => setData('github_private', e.target.checked)} />
                                                Privado
                                            </label>
                                            <span className="muted mono" style={{ fontSize: '12px', paddingBottom: '9px' }}>
                                                {data.github_owner || '…'}/{data.folder || '…'}
                                            </span>
                                        </div>
                                    )}
                                </div>
                            </AccordionContent>
                        </AccordionItem>
                    )}
                </Accordion>

                {Object.keys(errors).length > 0 && (
                    <div className="callout callout-danger" role="alert">
                        <div className="callout-body">
                            <strong>Confira os campos para continuar.</strong>
                            <ul>{[...new Set(Object.values(errors))].map((message) => <li key={message}>{message}</li>)}</ul>
                        </div>
                    </div>
                )}

                <div className="sticky-actions">
                    {data.source === 'template' && template ? (
                        <span className="muted truncate-1" style={{ fontSize: '12.5px', marginRight: 'auto' }}>
                            {template.name} · <code>{template.package}</code>
                        </span>
                    ) : (
                        <span className="spacer" />
                    )}
                    <Link href={route('dashboard')} className="btn btn-secondary">Cancelar</Link>
                    <button type="submit" className="btn btn-primary" disabled={processing || !canSubmit}>
                        {processing ? <Spinner /> : data.source === 'github' ? 'Clonar e configurar' : data.source === 'ai' ? 'Criar com IA' : 'Criar espaço'}
                    </button>
                </div>

                {recent.length > 0 && (
                    <section className="section">
                        <h6 className="section-label">Criados recentemente <span className="count">{recent.length}</span></h6>
                        <div className="panel">
                            {recent.map((p) => (
                                <Link
                                    key={p.id} href={route('provisions.show', p.id)}
                                    className="front-row"
                                    style={{ gridTemplateColumns: 'minmax(0, 1fr) auto' }}
                                >
                                    <span className="truncate-1" style={{ fontSize: '13.5px' }}>{p.name}</span>
                                    <span className={STATUS_TAG[p.status]}>{STATUS_LABEL[p.status]}{p.status === 'running' && p.step ? ` · ${p.step}` : ''}</span>
                                </Link>
                            ))}
                        </div>
                    </section>
                )}
            </form>
        </AuthenticatedLayout>
    );
}
