import MarkdownView from '@/Components/MarkdownView';
import Spinner from '@/Components/Spinner';
import { getJson, xsrfHeader } from '@/lib/http';
import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Pedidos dos agentes que esperam você (permissão, pergunta, plano), de
 * qualquer espaço, em qualquer tela. O terminal do projeto fica parado
 * até a resposta daqui (ver App\Domain\Agents\Approvals). Vários ao mesmo
 * tempo: grade de 2 colunas, com rolagem se passar da altura da tela.
 */
export default function ApprovalModal() {
    const [approvals, setApprovals] = useState([]);

    useEffect(() => {
        const load = () => getJson(route('approvals.index')).then((d) => setApprovals(d.approvals ?? [])).catch(() => {});
        load();

        // Evento perdido (aba dormindo, WebSocket caiu): relê ao voltar pra
        // aba e quando o Echo reconecta. Sem polling.
        const onVisible = () => document.visibilityState === 'visible' && load();
        document.addEventListener('visibilitychange', onVisible);
        if (!window.Echo) return () => document.removeEventListener('visibilitychange', onVisible);

        const channel = window.Echo.channel('projects');
        const onUpdated = ({ approval }) =>
            setApprovals((list) =>
                approval.status === 'pending'
                    ? [...list.filter((a) => a.id !== approval.id), approval]
                    : list.filter((a) => a.id !== approval.id),
            );
        channel.listen('.approval.updated', onUpdated);
        const connection = window.Echo.connector?.pusher?.connection;
        connection?.bind('connected', load);

        return () => {
            document.removeEventListener('visibilitychange', onVisible);
            channel.stopListening('.approval.updated', onUpdated);
            connection?.unbind('connected', load);
        };
    }, []);

    if (approvals.length === 0) return null;

    const done = (id) => setApprovals((list) => list.filter((a) => a.id !== id));

    return (
        <div className="approvals-backdrop" role="dialog" aria-modal="true" aria-label="Pedidos dos agentes">
            <div className="approvals-grid" data-single={approvals.length === 1 ? '' : undefined}>
                {approvals.map((a) => <ApprovalCard key={a.id} approval={a} onDone={() => done(a.id)} />)}
            </div>
        </div>
    );
}

const KIND_TITLE = { permission: 'Pede permissão', question: 'Pergunta', plan: 'Plano pra aprovar' };

function ApprovalCard({ approval, onDone }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const send = async (body) => {
        setBusy(true);
        setError(null);
        try {
            await getJson(route('approvals.answer', approval.id), {
                method: 'POST',
                headers: { ...xsrfHeader(), 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            });
            onDone();
        } catch (e) {
            setError(e.message);
            setBusy(false);
        }
    };

    return (
        <section className="approval-card">
            <header className="approval-head">
                <span className="approval-project">{approval.project.name}</span>
                <span className="tag tag-neutral">{KIND_TITLE[approval.kind]}</span>
                <span className="approval-spacer" />
                <Link href={route('projects.show', approval.project.id)} className="approval-link">Abrir terminal</Link>
            </header>
            {approval.kind === 'permission' && <PermissionBody approval={approval} busy={busy} send={send} />}
            {approval.kind === 'question' && <QuestionBody approval={approval} busy={busy} send={send} />}
            {approval.kind === 'plan' && <PlanBody approval={approval} busy={busy} send={send} />}
            {error && <p className="form-error" style={{ margin: 0 }}>{error}</p>}
        </section>
    );
}

// O que a ferramenta vai fazer, do jeito que o terminal mostraria.
function ToolInput({ tool, input = {} }) {
    if (tool === 'Bash') {
        return (
            <>
                {input.description && <p className="approval-desc">{input.description}</p>}
                <pre className="approval-pre">{input.command}</pre>
            </>
        );
    }
    if (['Edit', 'MultiEdit', 'Write', 'NotebookEdit'].includes(tool)) {
        const edits = input.edits ?? (input.old_string !== undefined ? [input] : []);
        return (
            <>
                <p className="approval-desc mono">{input.file_path ?? input.notebook_path}</p>
                {edits.map((e, i) => (
                    <div key={i} className="approval-diff">
                        {e.old_string && <pre className="approval-pre approval-old">{e.old_string}</pre>}
                        <pre className="approval-pre approval-new">{e.new_string}</pre>
                    </div>
                ))}
                {input.content !== undefined && <pre className="approval-pre approval-new">{input.content}</pre>}
            </>
        );
    }
    return <pre className="approval-pre">{JSON.stringify(input, null, 2)}</pre>;
}

// "Permitir sempre": a regra que o Claude sugeriu (ex.: Bash(npm test:*)).
function suggestionLabel(s) {
    const rules = (s.rules ?? []).map((r) => (r.ruleContent ? `${r.toolName}(${r.ruleContent})` : r.toolName)).filter(Boolean);
    if (rules.length) return `Sempre: ${rules.join(', ')}`;
    if (s.mode) return `Mudar para ${s.mode}`;
    if (s.directories) return `Liberar ${s.directories.join(', ')}`;
    return 'Permitir sempre';
}

function DenyBox({ busy, onDeny, label = 'Negar', placeholder = 'O que fazer em vez disso (opcional)' }) {
    const [open, setOpen] = useState(false);
    const [message, setMessage] = useState('');

    if (!open) {
        return <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => setOpen(true)}>{label}</button>;
    }
    return (
        <div className="approval-deny">
            <textarea className="input" rows={2} autoFocus placeholder={placeholder} value={message} onChange={(e) => setMessage(e.target.value)} />
            <div className="approval-actions">
                <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => setOpen(false)}>Voltar</button>
                <button type="button" className="btn btn-danger btn-sm" disabled={busy} onClick={() => onDeny(message)}>{busy ? <Spinner /> : label}</button>
            </div>
        </div>
    );
}

function PermissionBody({ approval, busy, send }) {
    const input = approval.payload.tool_input ?? {};
    const suggestions = approval.payload.permission_suggestions ?? [];

    return (
        <>
            <p className="approval-tool">{approval.tool_name}</p>
            <ToolInput tool={approval.tool_name} input={input} />
            <div className="approval-actions">
                <button type="button" className="btn btn-primary btn-sm" disabled={busy} onClick={() => send({ decision: 'allow' })}>{busy ? <Spinner /> : 'Permitir'}</button>
                {suggestions.map((s, i) => (
                    <button key={i} type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => send({ decision: 'allow', suggestion: i })}>{suggestionLabel(s)}</button>
                ))}
                <DenyBox busy={busy} onDeny={(message) => send({ decision: 'deny', message })} />
            </div>
        </>
    );
}

function QuestionBody({ approval, busy, send }) {
    const questions = approval.payload.tool_input?.questions ?? [];
    const [answers, setAnswers] = useState({});
    const [other, setOther] = useState({});

    const pick = (q, label) =>
        setAnswers((a) => {
            if (!q.multiSelect) return { ...a, [q.question]: label };
            const cur = a[q.question] ?? [];
            return { ...a, [q.question]: cur.includes(label) ? cur.filter((l) => l !== label) : [...cur, label] };
        });

    // "Outro": texto livre no lugar (ou junto, na múltipla) das opções.
    const final = Object.fromEntries(
        questions.map((q) => {
            const typed = (other[q.question] ?? '').trim();
            const chosen = answers[q.question];
            if (q.multiSelect) return [q.question, [...(chosen ?? []), ...(typed ? [typed] : [])]];
            return [q.question, typed || chosen];
        }),
    );
    const complete = questions.every((q) => (q.multiSelect ? final[q.question].length > 0 : Boolean(final[q.question])));

    return (
        <>
            {questions.map((q) => (
                <fieldset key={q.question} className="approval-question">
                    <legend>{q.question}</legend>
                    {q.options.map((o) => (
                        <label key={o.label} className="approval-option">
                            <input
                                type={q.multiSelect ? 'checkbox' : 'radio'} name={`q-${approval.id}-${q.question}`}
                                checked={q.multiSelect ? (answers[q.question] ?? []).includes(o.label) : answers[q.question] === o.label && !other[q.question]}
                                onChange={() => pick(q, o.label)}
                            />
                            <span>
                                <b>{o.label}</b>
                                {o.description && <span className="muted"> — {o.description}</span>}
                            </span>
                        </label>
                    ))}
                    <input className="input" placeholder="Outro…" value={other[q.question] ?? ''} onChange={(e) => setOther((s) => ({ ...s, [q.question]: e.target.value }))} />
                </fieldset>
            ))}
            <div className="approval-actions">
                <button type="button" className="btn btn-primary btn-sm" disabled={busy || !complete} onClick={() => send({ answers: final })}>{busy ? <Spinner /> : 'Responder'}</button>
                <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => send({ decision: 'terminal' })}>Responder no terminal</button>
            </div>
        </>
    );
}

function PlanBody({ approval, busy, send }) {
    return (
        <>
            <div className="approval-plan"><MarkdownView source={approval.payload.tool_input?.plan ?? ''} empty="Plano vazio." /></div>
            <div className="approval-actions">
                <button type="button" className="btn btn-primary btn-sm" disabled={busy} onClick={() => send({ decision: 'allow' })}>{busy ? <Spinner /> : approval.task ? 'Aprovar e executar (auto)' : 'Aprovar plano'}</button>
                <DenyBox busy={busy} label="Rejeitar" placeholder="O que mudar no plano" onDeny={(message) => send({ decision: 'deny', message })} />
            </div>
        </>
    );
}
