import Spinner from '@/Components/Spinner';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import Dialog from '@/Components/ui/Dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { getJson } from '@/lib/http';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

const QUICK = ['mysql', 'redis', 'mailpit'];

const CREDENTIAL_LABEL = { root_password: 'Senha root', email: 'E-mail', password: 'Senha' };
const ROOT_USER = { mysql: 'root', mariadb: 'root', postgres: 'postgres' };

function Copy({ value }) {
    const [done, setDone] = useState(false);
    return (
        <button
            type="button" className="btn btn-ghost btn-xs" title="Copiar"
            onClick={() => navigator.clipboard?.writeText(String(value ?? '')).then(() => { setDone(true); setTimeout(() => setDone(false), 1200); })}
        >
            {done ? '✓' : 'Copiar'}
        </button>
    );
}

function Secret({ value }) {
    const [shown, setShown] = useState(false);
    if (value == null || value === '') return <span className="muted">—</span>;
    return (
        <span className="secret">
            <code className="mono">{shown ? value : '••••••••••'}</code>
            <button type="button" className="btn btn-ghost btn-xs" onClick={() => setShown((v) => !v)}>{shown ? 'Ocultar' : 'Mostrar'}</button>
            <Copy value={value} />
        </span>
    );
}

function Row({ label, children }) {
    return (
        <div className="kv-row">
            <span className="kv-key">{label}</span>
            <span className="kv-value">{children}</span>
        </div>
    );
}

function NewServiceDialog({ catalog, categories, initialType, onClose }) {
    const { data, setData, post, processing, errors } = useForm({ type: initialType ?? catalog[0].type, name: initialType ?? catalog[0].type, version: '', host_port: '' });
    const [nameTouched, setNameTouched] = useState(false);
    const def = catalog.find((c) => c.type === data.type);

    const pick = (type) => setData((d) => ({ ...d, type, version: '', name: nameTouched ? d.name : type }));
    const submit = (e) => {
        e.preventDefault();
        post(route('services.store'), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Dialog as="form" title="Novo serviço" onClose={processing ? undefined : onClose} onSubmit={submit} style={{ width: 560, maxWidth: 'calc(100vw - 32px)' }}>
            {Object.entries(categories).map(([key, label]) => {
                const items = catalog.filter((c) => c.category === key);
                if (!items.length) return null;
                return (
                    <div key={key} className="field">
                        <label>{label}</label>
                        <div className="segmented" style={{ flexWrap: 'wrap' }}>
                            {items.map((c) => (
                                <button key={c.type} type="button" className="segmented-item" data-active={data.type === c.type} onClick={() => pick(c.type)}>
                                    {c.label}
                                </button>
                            ))}
                        </div>
                    </div>
                );
            })}

            <div className="grid-2">
                <div className="field">
                    <label>Nome</label>
                    <input className="input mono" value={data.name} onChange={(e) => { setNameTouched(true); setData('name', e.target.value.toLowerCase()); }} />
                    <p className="form-hint mono" style={{ margin: 0 }}>cockpit-{data.name || '…'}{def?.ui ? ` · ${data.name || '…'}.localhost` : ''}</p>
                </div>
                <div className="field">
                    <label>Versão</label>
                    <select className="input" value={data.version} onChange={(e) => setData('version', e.target.value)}>
                        {def?.versions.map((v, i) => <option key={v} value={i === 0 ? '' : v}>{def.image}:{v}</option>)}
                    </select>
                </div>
                {def?.port && (
                    <div className="field">
                        <label>Porta no host <span className="muted">(opcional)</span></label>
                        <input className="input" type="number" placeholder={`ex. ${def.port}`} value={data.host_port} onChange={(e) => setData('host_port', e.target.value)} />
                    </div>
                )}
            </div>

            {(errors.service || errors.name || errors.version || errors.host_port) && (
                <p className="form-error">{errors.service ?? errors.name ?? errors.version ?? errors.host_port}</p>
            )}

            <div className="dialog-actions">
                <button type="button" className="btn btn-secondary" onClick={onClose} disabled={processing}>Cancelar</button>
                <button type="submit" className="btn btn-primary" disabled={processing || !data.name}>{processing ? <Spinner /> : 'Instalar'}</button>
            </div>
        </Dialog>
    );
}

function RemoveDialog({ service, onClose }) {
    const [deleteData, setDeleteData] = useState(false);
    const [busy, setBusy] = useState(false);
    const remove = () => {
        setBusy(true);
        router.delete(route('services.destroy', service.id), { data: { delete_data: deleteData }, preserveScroll: true, onSuccess: onClose, onFinish: () => setBusy(false) });
    };

    return (
        <Dialog title={`Remover ${service.name}?`} onClose={busy ? undefined : onClose}>
            {service.managed ? (
                <label className="check">
                    <input type="checkbox" checked={deleteData} onChange={(e) => setDeleteData(e.target.checked)} />
                    Apagar os dados (volume) também
                </label>
            ) : (
                <p className="dialog-body">Sai do Cockpit; o container {service.container} continua.</p>
            )}
            {service.projects.length > 0 && <p className="form-hint" style={{ margin: 0 }}>Usado por: {service.projects.map((p) => p.name).join(', ')}</p>}
            <div className="dialog-actions">
                <button type="button" className="btn btn-secondary" onClick={onClose} disabled={busy}>Cancelar</button>
                <button type="button" className="btn btn-danger" onClick={remove} disabled={busy}>{busy ? <Spinner /> : 'Remover'}</button>
            </div>
        </Dialog>
    );
}

function Databases({ service }) {
    const { data, setData, post, processing, errors, reset } = useForm({ name: '', username: '', password: '' });
    const submit = (e) => {
        e.preventDefault();
        post(route('services.databases.store', service.id), { preserveScroll: true, onSuccess: () => reset() });
    };
    const drop = (db) => {
        if (window.confirm(`Apagar o banco ${db.name} e o usuário ${db.username}?`)) {
            router.delete(route('services.databases.destroy', db.id), { preserveScroll: true });
        }
    };

    return (
        <div className="stack" style={{ gap: 8 }}>
            <h6 className="section-label">Bancos <span className="count">{service.databases.length}</span></h6>
            {service.databases.length > 0 && (
                <div className="db-list">
                    {service.databases.map((db) => (
                        <div key={db.id} className="db-row">
                            <code className="mono">{db.name}</code>
                            <span className="mono muted">{db.username}</span>
                            <Secret value={db.password} />
                            <span className="muted truncate-1">{db.projects.join(', ')}</span>
                            <button type="button" className="btn btn-ghost btn-xs" onClick={() => drop(db)} title="Apagar banco">✕</button>
                        </div>
                    ))}
                </div>
            )}
            <form onSubmit={submit} className="db-form">
                <input className="input mono" placeholder="nome_do_banco" value={data.name} onChange={(e) => setData('name', e.target.value)} />
                <input className="input mono" placeholder="usuário (opcional)" value={data.username} onChange={(e) => setData('username', e.target.value)} />
                <input className="input mono" placeholder="senha (gera se vazio)" value={data.password} onChange={(e) => setData('password', e.target.value)} />
                <button type="submit" className="btn btn-secondary btn-sm" disabled={processing || !data.name}>{processing ? <Spinner /> : 'Criar banco'}</button>
            </form>
            {(errors.database || errors.name || errors.password) && <p className="form-error">{errors.database ?? errors.name ?? errors.password}</p>}
        </div>
    );
}

function Logs({ service }) {
    const [log, setLog] = useState(null);
    const load = () => getJson(route('services.logs', service.id)).then((j) => setLog(j.log)).catch((e) => setLog(e.message));
    return log === null ? (
        <button type="button" className="btn btn-ghost btn-sm" onClick={load} style={{ alignSelf: 'flex-start' }}>Ver logs</button>
    ) : (
        <pre className="service-log">{log || 'Sem saída.'}<button type="button" className="btn btn-ghost btn-xs" onClick={load}>↻</button></pre>
    );
}

function ServiceItem({ service, onRemove }) {
    const [busy, setBusy] = useState(null);
    const running = service.state === 'running';
    const act = (action) => {
        setBusy(action);
        router.post(route('services.action', { service: service.id, action }), {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    return (
        <AccordionItem value={String(service.id)}>
            <AccordionTrigger
                actions={(
                    <>
                        {service.url && running && <a href={service.url} target="_blank" rel="noreferrer" className="btn btn-ghost btn-sm">Abrir ↗</a>}
                        <button type="button" className="btn btn-secondary btn-sm" disabled={!!busy || service.state === 'missing'} onClick={() => act(running ? 'stop' : 'start')}>
                            {busy === 'stop' || busy === 'start' ? <Spinner /> : running ? 'Parar' : 'Iniciar'}
                        </button>
                    </>
                )}
            >
                <span className="status-dot" data-status={running ? 'running' : 'idle'} title={service.status} />
                <span style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                    <span className="row">
                        {service.name}
                        <span className="tag tag-neutral">{service.label} {service.version}</span>
                        {!service.managed && <span className="tag tag-outline" title="Container existente, registrado como está">adotado</span>}
                    </span>
                    <span className="muted mono truncate-1" style={{ fontSize: 12, fontWeight: 400 }}>
                        {service.host}{service.port ? `:${service.port}` : ''}{service.host_port ? ` · host :${service.host_port}` : ''} · {service.status}
                    </span>
                </span>
            </AccordionTrigger>
            <AccordionContent>
                <div className="stack">
                    <div className="kv">
                        <Row label="Host (rede Docker)"><code className="mono">{service.host}</code><Copy value={service.host} /></Row>
                        {service.port && <Row label="Porta"><code className="mono">{service.port}</code></Row>}
                        {service.host_port && <Row label="No seu PC"><code className="mono">localhost:{service.host_port}</code><Copy value={`localhost:${service.host_port}`} /></Row>}
                        {ROOT_USER[service.type] && <Row label="Usuário root"><code className="mono">{ROOT_USER[service.type]}</code></Row>}
                        {Object.entries(service.credentials).map(([k, v]) => (
                            <Row key={k} label={CREDENTIAL_LABEL[k] ?? k}>{k === 'email' ? <code className="mono">{v}</code> : <Secret value={v} />}</Row>
                        ))}
                        {service.url && <Row label="Painel"><a href={service.url} target="_blank" rel="noreferrer" className="mono">{service.url.replace('http://', '')}</a></Row>}
                        {service.projects.length > 0 && <Row label="Projetos">{service.projects.map((p) => <Link key={p.id} href={route('projects.show', p.id)} className="tag tag-neutral">{p.name}</Link>)}</Row>}
                    </div>

                    {service.is_database && <Databases service={service} />}

                    <Logs service={service} />

                    <div className="row" style={{ justifyContent: 'flex-end', gap: 6 }}>
                        <button type="button" className="btn btn-ghost btn-sm" disabled={!!busy || !running} onClick={() => act('restart')}>{busy === 'restart' ? <Spinner /> : 'Reiniciar'}</button>
                        <button type="button" className="btn btn-ghost btn-sm menu-item-danger" onClick={() => onRemove(service)}>Remover…</button>
                    </div>
                </div>
            </AccordionContent>
        </AccordionItem>
    );
}

export default function ServicesIndex({ services, catalog, categories }) {
    const { errors } = usePage().props;
    const [creating, setCreating] = useState(null); // tipo inicial | true
    const [removing, setRemoving] = useState(null);
    const quick = QUICK.filter((t) => !services.some((s) => s.type === t));

    return (
        <AuthenticatedLayout>
            <Head title="Serviços" />

            <div className="page page-narrow">
                <header className="page-header">
                    <div>
                        <h1 className="page-title">Serviços</h1>
                        <p className="page-subtitle">Bancos, cache e e-mail compartilhados entre os projetos.</p>
                    </div>
                    <button type="button" className="btn btn-primary" onClick={() => setCreating(true)}>+ Novo serviço</button>
                </header>

                {errors.service && <p className="form-error">{errors.service}</p>}

                {services.length === 0 && (
                    <div className="empty" style={{ padding: '32px 0' }}>
                        <span>Nenhum serviço ainda.</span>
                    </div>
                )}

                {quick.length > 0 && (
                    <div className="row" style={{ gap: 6, marginBottom: 16 }}>
                        <span className="muted" style={{ fontSize: 12 }}>Instalar:</span>
                        {quick.map((t) => (
                            <button key={t} type="button" className="btn btn-secondary btn-sm" onClick={() => setCreating(t)}>
                                {catalog.find((c) => c.type === t)?.label}
                            </button>
                        ))}
                    </div>
                )}

                {Object.entries(categories).map(([key, label]) => {
                    const items = services.filter((s) => s.category === key);
                    if (!items.length) return null;
                    return (
                        <section key={key} style={{ marginBottom: 20 }}>
                            <h6 className="section-label">{label} <span className="count">{items.length}</span></h6>
                            <Accordion type="multiple" variant="bordered">
                                {items.map((s) => <ServiceItem key={s.id} service={s} onRemove={setRemoving} />)}
                            </Accordion>
                        </section>
                    );
                })}
            </div>

            {creating && (
                <NewServiceDialog catalog={catalog} categories={categories} initialType={creating === true ? null : creating} onClose={() => setCreating(null)} />
            )}
            {removing && <RemoveDialog service={removing} onClose={() => setRemoving(null)} />}
        </AuthenticatedLayout>
    );
}
