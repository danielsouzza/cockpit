import Spinner from '@/Components/Spinner';
import { Accordion, AccordionContent, AccordionItem, AccordionTrigger } from '@/Components/ui/Accordion';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useRef, useState } from 'react';

const STATUS = {
    pending: { label: 'Na fila', tag: 'tag tag-neutral' },
    running: { label: 'Criando', tag: 'tag tag-accent' },
    succeeded: { label: 'Pronto', tag: 'tag tag-outline' },
    failed: { label: 'Falhou', tag: 'tag tag-neutral' },
};

// O worker marca cada etapa com uma linha "▸ Rótulo" (ProvisionRun::step);
// o que vem antes da primeira vira "Preparando".
function parseSteps(log) {
    const steps = [{ label: 'Preparando', lines: [] }];

    for (const line of log.split('\n')) {
        if (line.startsWith('▸ ')) steps.push({ label: line.slice(2).trim(), lines: [] });
        else steps[steps.length - 1].lines.push(line);
    }

    return steps
        .map((step, i) => ({ key: `${i}`, label: step.label, text: step.lines.join('\n').trim() }))
        .filter((step, i) => i > 0 || step.text);
}

function StepIcon({ state }) {
    if (state === 'active') return <span className="step-icon" data-state="active"><Spinner size={13} /></span>;
    return <span className="step-icon" data-state={state}>{state === 'failed' ? '✕' : '✓'}</span>;
}

// Rola pro fim enquanto você está colado no fim — igual ao log bruto.
function useStickyScroll(dep) {
    const ref = useRef(null);
    const stick = useRef(true);

    useEffect(() => {
        const el = ref.current;
        if (el && stick.current) el.scrollTop = el.scrollHeight;
    }, [dep]);

    const onScroll = (e) => {
        const el = e.currentTarget;
        stick.current = el.scrollHeight - el.scrollTop - el.clientHeight < 40;
    };

    return { ref, onScroll };
}

function StepLog({ text, follow }) {
    const sticky = useStickyScroll(follow ? text : null);
    return (
        <pre ref={sticky.ref} onScroll={sticky.onScroll} className="log-pre" style={{ maxHeight: '320px' }}>
            {text || '—'}
        </pre>
    );
}

export default function Provision({ provision: initial }) {
    const [provision, setProvision] = useState(initial);
    const [log, setLog] = useState(initial.log ?? '');
    const [view, setView] = useState('steps'); // steps | raw
    const offset = useRef(initial.log_length ?? 0);
    const raw = useStickyScroll(log);

    const active = provision.status === 'pending' || provision.status === 'running';
    const isFront = provision.source === 'worktree';

    // "Claude configura": pronto aqui = clone registrado e terminal aberto;
    // o resto acontece no espaço.
    useEffect(() => {
        if (provision.claude && provision.status === 'succeeded' && provision.project_id && initial.status !== 'succeeded') {
            router.visit(route('projects.show', provision.project_id));
        }
    }, [provision.status]);

    // Poll incremental: só o pedaço novo do log a cada volta.
    useEffect(() => {
        if (!active) return;
        let cancelled = false;

        const tick = async () => {
            try {
                const res = await fetch(route('provisions.status', { provision: provision.id, offset: offset.current }), {
                    headers: { Accept: 'application/json' },
                });
                const data = await res.json();
                if (cancelled) return;
                offset.current = data.log_length;
                if (data.log) setLog((current) => current + data.log);
                setProvision(data);
            } catch {
                // rede piscou — próxima volta tenta de novo
            }
        };

        const timer = setInterval(tick, 1500);
        return () => {
            cancelled = true;
            clearInterval(timer);
        };
    }, [active, provision.id]);

    const steps = useMemo(() => parseSteps(log), [log]);
    const lastKey = steps.length ? steps[steps.length - 1].key : null;

    // Etapa nova → abre ela; as que você abriu à mão continuam abertas.
    const [openSteps, setOpenSteps] = useState(lastKey ? [lastKey] : []);
    useEffect(() => {
        if (lastKey) setOpenSteps((current) => (current.includes(lastKey) ? current : [...current, lastKey]));
    }, [lastKey]);

    const stepState = (i) => {
        if (i < steps.length - 1) return 'done';
        if (active) return 'active';
        return provision.status === 'failed' ? 'failed' : 'done';
    };

    const meta = STATUS[provision.status] ?? STATUS.pending;

    return (
        <AuthenticatedLayout>
            <Head title={`Criando ${provision.name}`} />

            <div className="page page-narrow">
                <header className="page-header" style={{ marginBottom: '20px' }}>
                    <div style={{ minWidth: 0 }}>
                        <Link href={isFront ? route('projects.show', provision.parent_id) : route('projects.new')} className="back-link">
                            {isFront ? '← Voltar ao projeto' : '← Novo espaço'}
                        </Link>
                        <div className="row" style={{ gap: '10px' }}>
                            <h1 className="page-title truncate-1">{provision.name}</h1>
                            <span className={meta.tag}>{meta.label}</span>
                        </div>
                        <p className="page-subtitle mono">
                            {isFront ? provision.path : (
                                <>{provision.source === 'template' ? `template ${provision.template}` : provision.source === 'ai' ? 'com IA' : provision.repository} → {provision.path}</>
                            )}
                        </p>
                    </div>
                    <div className="segmented">
                        <button type="button" className="segmented-item" data-active={view === 'steps'} onClick={() => setView('steps')}>Etapas</button>
                        <button type="button" className="segmented-item" data-active={view === 'raw'} onClick={() => setView('raw')}>Log completo</button>
                    </div>
                </header>

                <div className="stack" style={{ gap: '16px' }}>
                    {active && (
                        <div className="callout callout-accent">
                            <Spinner />
                            <span className="callout-body">
                                {provision.step ? `${provision.step}…` : 'Na fila…'}
                                {isFront && ' Você pode sair desta página enquanto a criação continua.'}
                            </span>
                        </div>
                    )}

                    {provision.status === 'succeeded' && (
                        <div className="callout callout-success" style={{ alignItems: 'center' }}>
                            <span className="callout-body">
                                <span className="callout-title">{isFront ? 'Frente criada' : 'Espaço criado'}</span>
                                <span className="muted"> — já registrado no Cockpit.</span>
                            </span>
                            <div className="row" style={{ flex: 'none' }}>
                                <a href={provision.url} target="_blank" rel="noreferrer" className="btn btn-secondary">Abrir {provision.slug}.localhost ↗</a>
                                {provision.project_id && (
                                    <Link href={route('projects.show', provision.project_id)} className="btn btn-primary">{isFront ? 'Abrir frente' : 'Ir pro espaço'}</Link>
                                )}
                            </div>
                        </div>
                    )}

                    {provision.status === 'failed' && (
                        <div className="callout callout-danger" style={{ flexDirection: 'column', gap: '8px' }}>
                            <span className="callout-title" style={{ color: '#e08a8a' }}>{isFront ? 'Falha ao criar a frente' : 'Falhou — o que este run criou foi desfeito.'}</span>
                            {provision.error && <pre className="log-pre" style={{ maxHeight: '200px' }}>{provision.error}</pre>}
                        </div>
                    )}

                    {view === 'raw' ? (
                        <pre ref={raw.ref} onScroll={raw.onScroll} className="log-pre" style={{ minHeight: '320px', maxHeight: '60vh' }}>
                            {log || 'Aguardando o worker…'}
                        </pre>
                    ) : steps.length === 0 ? (
                        <div className="empty">Aguardando o worker…</div>
                    ) : (
                        <Accordion type="multiple" variant="bordered" value={openSteps} onValueChange={setOpenSteps}>
                            {steps.map((step, i) => (
                                <AccordionItem key={step.key} value={step.key}>
                                    <AccordionTrigger>
                                        <StepIcon state={stepState(i)} />
                                        <span className="truncate-1">{step.label}</span>
                                        <span className="acc-summary">
                                            {step.text ? `${step.text.split('\n').length} linhas` : ''}
                                        </span>
                                    </AccordionTrigger>
                                    <AccordionContent>
                                        <StepLog text={step.text} follow={i === steps.length - 1} />
                                    </AccordionContent>
                                </AccordionItem>
                            ))}
                        </Accordion>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
