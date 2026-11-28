import Spinner from '@/Components/Spinner';
import { getJson, xsrfHeader } from '@/lib/http';
import { Link } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';

const send = (url, method, body) => getJson(url, {
    method,
    headers: { 'Content-Type': 'application/json', ...xsrfHeader() },
    body: JSON.stringify(body),
});

function ConnectService({ project, file, available, linked, disabled, onDone }) {
    const [serviceId, setServiceId] = useState('');
    const [database, setDatabase] = useState('new');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const options = available.filter((s) => !linked.some((l) => l.id === s.id));
    const service = available.find((s) => String(s.id) === serviceId);

    const connect = () => {
        setBusy(true);
        setError(null);
        send(route('projects.env.connect', project.id), 'POST', { service_id: serviceId, file, database: service?.category === 'database' ? database : null })
            .then(() => { setServiceId(''); onDone(); })
            .catch((e) => setError(e.message))
            .finally(() => setBusy(false));
    };

    if (!available.length) {
        return <Link href={route('services.index')} className="btn btn-ghost btn-sm">Instalar serviços</Link>;
    }

    return (
        <div className="env-connect">
            <select className="input" value={serviceId} disabled={disabled} title={disabled ? 'Salve antes' : undefined} onChange={(e) => { setServiceId(e.target.value); setDatabase('new'); }}>
                <option value="">Conectar serviço…</option>
                {options.map((s) => <option key={s.id} value={s.id}>{s.name} ({s.label})</option>)}
            </select>
            {service?.category === 'database' && (
                <select className="input" value={database} onChange={(e) => setDatabase(e.target.value)}>
                    <option value="new">Novo banco: {project.slug.replace(/-/g, '_')}</option>
                    {service.databases.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                </select>
            )}
            {serviceId && <button type="button" className="btn btn-secondary btn-sm" onClick={connect} disabled={busy}>{busy ? <Spinner /> : 'Conectar'}</button>}
            {error && <span className="form-error" style={{ margin: 0 }}>{error}</span>}
        </div>
    );
}

/**
 * .env do projeto como texto puro + serviços ligados. Containers que
 * leem env_file precisam ser recriados pra pegar a mudança.
 */
export default function EnvironmentPanel({ project }) {
    const [state, setState] = useState(null); // {files, file, content, linked, available}
    const [text, setText] = useState('');
    const [saving, setSaving] = useState(false);
    const [recreating, setRecreating] = useState(false);
    const [message, setMessage] = useState(null);
    const [error, setError] = useState(null);

    const load = useCallback((file) => {
        getJson(route('projects.env.show', { project: project.id, file }))
            .then((json) => { setState(json); setText(json.content); setError(null); })
            .catch((e) => setError(e.message));
    }, [project.id]);

    useEffect(() => { load(); }, [load]);

    const dirty = state && text !== state.content;

    const save = () => {
        setSaving(true);
        setError(null);
        send(route('projects.env.update', project.id), 'PUT', { file: state.file, content: text })
            .then(() => { setMessage('Salvo'); load(state.file); })
            .catch((e) => setError(e.message))
            .finally(() => setSaving(false));
    };

    const recreate = () => {
        setRecreating(true);
        setError(null);
        send(route('projects.docker.recreate', project.id), 'POST', {})
            .then(() => setMessage('Containers recriados'))
            .catch((e) => setError(e.message))
            .finally(() => setRecreating(false));
    };

    const disconnect = (service) => send(route('projects.env.disconnect', { project: project.id, service: service.id }), 'DELETE', {}).then(() => load(state.file));

    useEffect(() => {
        if (!message) return undefined;
        const t = setTimeout(() => setMessage(null), 2500);
        return () => clearTimeout(t);
    }, [message]);

    if (!state) {
        return <div className="empty" style={{ flex: 1, justifyContent: 'center' }}>{error ?? <Spinner />}</div>;
    }

    return (
        <div className="env">
            <div className="env-services">
                {state.linked.map((s) => (
                    <span key={s.id} className="env-chip" title={s.label}>
                        {s.name}{s.database ? ` · ${s.database}` : ''}
                        <button type="button" onClick={() => disconnect(s)} title="Desligar (não mexe no .env)">×</button>
                    </span>
                ))}
                <ConnectService project={project} file={state.file} available={state.available} linked={state.linked} disabled={dirty} onDone={() => load(state.file)} />
            </div>

            <div className="logs-toolbar">
                {state.files.length > 1 && (
                    <select className="logs-select mono" value={state.file} onChange={(e) => load(e.target.value)} disabled={dirty}>
                        {state.files.map((file) => <option key={file} value={file}>{file}</option>)}
                    </select>
                )}
                <span style={{ flex: 1 }} />
                {message && <span className="muted" style={{ fontSize: 12 }}>{message} ✓</span>}
                <button type="button" className="btn btn-ghost btn-xs" onClick={recreate} disabled={recreating || dirty} title="docker compose up -d --force-recreate">
                    {recreating ? <Spinner /> : 'Recriar containers'}
                </button>
                {dirty && <button type="button" className="btn btn-ghost btn-xs" onClick={() => setText(state.content)}>Descartar</button>}
                <button type="button" className="btn btn-primary btn-xs" onClick={save} disabled={!dirty || saving}>{saving ? <Spinner /> : 'Salvar'}</button>
            </div>

            {error && <p className="form-error" style={{ margin: '0 0 8px' }}>{error}</p>}

            <textarea
                className="env-raw mono" spellCheck={false} placeholder="APP_NAME=…"
                value={text} onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => { if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); if (dirty && !saving) save(); } }}
            />
        </div>
    );
}
