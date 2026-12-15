import MarkdownView from '@/Components/MarkdownView';
import { useEffect, useRef, useState } from 'react';
import OpenCodeQuestionPrompt from './OpenCodeQuestionPrompt';
import { ToolInput, toolLabel, toolSummary } from './Timeline';

/** Pedido de permissão / pergunta / plano, no lugar da caixa de mensagem. */
export default function PermissionPrompt({ request, send, agent = 'Claude', error }) {
    const answer = (behavior, extra = {}) => send({ type: 'permission_answer', id: request.id, behavior, ...extra });

    if (request.questions) return <OpenCodeQuestionPrompt questions={request.questions} error={error}
        onAnswer={(answers) => send({ type: 'question_answer', id: request.id, answers })} />;
    if (request.simple) return (
        <div className="cc-prompt">
            <div className="cc-prompt-title">Permitir que {agent} use {toolLabel(request.toolName)}?</div>
            {request.reason && <div className="cc-prompt-reason">{request.reason}</div>}
            <div className="cc-prompt-body"><ToolInput tool={{ name: request.toolName, input: request.input }} /></div>
            <div className="cc-choices">
                <button type="button" className="cc-choice" onClick={() => answer('allow')}>Permitir uma vez</button>
                <button type="button" className="cc-choice" onClick={() => answer('deny')}>Recusar</button>
            </div>
        </div>
    );

    if (request.toolName === 'AskUserQuestion') return <Questions request={request} answer={answer} />;
    if (request.toolName === 'ExitPlanMode') return <PlanApproval request={request} answer={answer} />;
    return <ToolApproval request={request} answer={answer} />;
}

function useKeys(handlers, active = true) {
    const ref = useRef(handlers);
    ref.current = handlers;
    useEffect(() => {
        if (!active) return undefined;
        const onKey = (e) => {
            if (e.target.closest?.('textarea, input')) return;
            const fn = ref.current[e.key];
            if (fn) {
                e.preventDefault();
                fn();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [active]);
}

function ToolApproval({ request, answer }) {
    const [denying, setDenying] = useState(false);
    const [message, setMessage] = useState('');
    const verb = request.toolName === 'Bash' ? 'rodar este comando' : ['Edit', 'Write', 'MultiEdit'].includes(request.toolName) ? 'editar este arquivo' : `usar ${toolLabel(request.toolName)}`;

    useKeys({ 1: () => answer('allow'), 2: () => request.alwaysLabel && answer('allow', { always: true }), 3: () => setDenying(true), Escape: () => answer('deny') }, !denying);

    return (
        <div className="cc-prompt">
            <div className="cc-prompt-title">
                Permitir que o Claude possa {verb}?
                {toolSummary(request.toolName, request.input) && request.toolName !== 'Bash' && <span className="cc-prompt-sub">{toolSummary(request.toolName, request.input)}</span>}
            </div>
            {request.reason && <div className="cc-prompt-reason">{request.reason}</div>}
            <div className="cc-prompt-body">
                <ToolInput tool={{ name: request.toolName, input: request.input }} />
            </div>
            <div className="cc-choices">
                <button type="button" className="cc-choice" onClick={() => answer('allow')}>
                    <kbd>1</kbd> Sim
                </button>
                {request.alwaysLabel && (
                    <button type="button" className="cc-choice" onClick={() => answer('allow', { always: true })}>
                        <kbd>2</kbd> Sim, e não perguntar de novo pra <code>{request.alwaysLabel}</code>
                    </button>
                )}
                {denying ? (
                    <form
                        className="cc-choice cc-choice-form"
                        onSubmit={(e) => {
                            e.preventDefault();
                            answer('deny', message.trim() ? { message: message.trim() } : {});
                        }}
                    >
                        <kbd>3</kbd>
                        <input autoFocus value={message} onChange={(e) => setMessage(e.target.value)} placeholder="O que o Claude deve fazer diferente?" onKeyDown={(e) => e.key === 'Escape' && answer('deny')} />
                    </form>
                ) : (
                    <button type="button" className="cc-choice" onClick={() => setDenying(true)}>
                        <kbd>3</kbd> Não, e dizer ao Claude o que fazer diferente
                    </button>
                )}
            </div>
        </div>
    );
}

function PlanApproval({ request, answer }) {
    const [feedback, setFeedback] = useState('');
    const [editing, setEditing] = useState(false);
    useKeys({ 1: () => answer('allow'), 2: () => setEditing(true), Escape: () => answer('deny') }, !editing);

    return (
        <div className="cc-prompt">
            <div className="cc-prompt-title">Plano pronto. Pode seguir?</div>
            <div className="cc-plan"><MarkdownView source={request.input?.plan ?? ''} empty="" /></div>
            <div className="cc-choices">
                <button type="button" className="cc-choice" onClick={() => answer('allow')}>
                    <kbd>1</kbd> Sim, pode executar
                </button>
                {editing ? (
                    <form className="cc-choice cc-choice-form" onSubmit={(e) => { e.preventDefault(); answer('deny', { message: feedback.trim() || 'Continue planejando.' }); }}>
                        <kbd>2</kbd>
                        <input autoFocus value={feedback} onChange={(e) => setFeedback(e.target.value)} placeholder="O que mudar no plano?" />
                    </form>
                ) : (
                    <button type="button" className="cc-choice" onClick={() => setEditing(true)}>
                        <kbd>2</kbd> Não, continuar planejando
                    </button>
                )}
            </div>
        </div>
    );
}

function Questions({ request, answer }) {
    const questions = request.input?.questions ?? [];
    const [step, setStep] = useState(0);
    const [answers, setAnswers] = useState({});
    const [other, setOther] = useState('');
    const q = questions[step];

    const commit = (value) => {
        const next = { ...answers, [q.question]: value };
        setAnswers(next);
        setOther('');
        if (step + 1 < questions.length) setStep(step + 1);
        else answer('allow', { updatedInput: { ...request.input, answers: next } });
    };

    const toggle = (label) => {
        const cur = new Set((answers[q.question] ?? '').split(', ').filter(Boolean));
        cur.has(label) ? cur.delete(label) : cur.add(label);
        setAnswers({ ...answers, [q.question]: [...cur].join(', ') });
    };

    if (!q) return null;
    const selected = new Set((answers[q.question] ?? '').split(', ').filter(Boolean));

    return (
        <div className="cc-prompt">
            {questions.length > 1 && (
                <div className="cc-q-steps">
                    {questions.map((x, i) => <span key={x.question} data-active={i === step ? '' : undefined} data-done={i < step ? '' : undefined}>{x.header || i + 1}</span>)}
                </div>
            )}
            <div className="cc-prompt-title">{q.question}</div>
            <div className="cc-choices">
                {q.options.map((o, i) => (
                    <button key={o.label} type="button" className="cc-choice" data-selected={selected.has(o.label) ? '' : undefined} onClick={() => (q.multiSelect ? toggle(o.label) : commit(o.label))}>
                        <kbd>{i + 1}</kbd>
                        <span className="cc-choice-text">
                            {o.label}
                            {o.description && <span className="cc-choice-desc">{o.description}</span>}
                        </span>
                    </button>
                ))}
                <form className="cc-choice cc-choice-form" onSubmit={(e) => { e.preventDefault(); if (other.trim()) commit(other.trim()); }}>
                    <kbd>{q.options.length + 1}</kbd>
                    <input value={other} onChange={(e) => setOther(e.target.value)} placeholder="Outra resposta…" />
                </form>
            </div>
            <div className="cc-prompt-foot">
                {q.multiSelect && (
                    <button type="button" className="btn btn-primary btn-xs" disabled={!selected.size} onClick={() => commit(answers[q.question])}>
                        {step + 1 < questions.length ? 'Próxima' : 'Enviar'}
                    </button>
                )}
                <button type="button" className="btn btn-secondary btn-xs" onClick={() => answer('deny')}>Pular</button>
            </div>
        </div>
    );
}
