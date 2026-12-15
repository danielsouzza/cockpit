import { useEffect, useRef, useState } from 'react';
import { IconCheck } from './icons';

export default function OpenCodeQuestionPrompt({ questions, disabled, error, onAnswer }) {
    const [step, setStep] = useState(0);
    const [answers, setAnswers] = useState(() => questions.map(() => ({ choices: [], custom: '' })));
    const [submitting, setSubmitting] = useState(false);
    const heading = useRef(null);
    const question = questions[step];
    const { choices, custom } = answers[step] ?? { choices: [], custom: '' };
    const blocked = disabled || submitting;
    const isLast = step === questions.length - 1;

    useEffect(() => {
        heading.current?.focus({ preventScroll: true });
    }, [step]);

    useEffect(() => {
        if (error || disabled) setSubmitting(false);
    }, [error, disabled]);

    if (!question) return null;

    const update = (change) => setAnswers((current) =>
        current.map((answer, index) => index === step ? change(answer) : answer),
    );

    const select = (label) => update((answer) => {
        if (!question.multiple) return { choices: [label], custom: '' };
        const choices = answer.choices.includes(label)
            ? answer.choices.filter((value) => value !== label)
            : [...answer.choices, label];
        return { ...answer, choices };
    });

    const submit = (event) => {
        event.preventDefault();
        if (blocked || (!choices.length && !custom.trim())) return;
        if (!isLast) {
            setStep(step + 1);
            return;
        }
        const result = answers.map(({ choices, custom }) => [...new Set([...choices, custom.trim()].filter(Boolean))]);
        if (onAnswer(result)) setSubmitting(true);
    };

    return (
        <form className="cc-prompt cc-opencode-question" onSubmit={submit} aria-busy={submitting}>
            {questions.length > 1 && (
                <div className="cc-q-steps">
                    {questions.map(({ header }, index) => (
                        <span key={index} data-active={index === step ? '' : undefined} data-done={index < step ? '' : undefined}>
                            {header || index + 1}
                        </span>
                    ))}
                </div>
            )}
            <h2 className="cc-prompt-title" ref={heading} tabIndex={-1}>{question.question}</h2>
            <p className="cc-prompt-reason">{question.multiple ? 'Você pode selecionar mais de uma opção.' : 'Selecione uma opção.'}</p>
            <div className="cc-choices">
                {question.options.map(({ label, description }) => {
                    const selected = choices.includes(label);
                    return (
                        <button key={label} type="button" className="cc-choice" aria-pressed={selected} data-selected={selected ? '' : undefined} disabled={blocked} onClick={() => select(label)}>
                            <span className="cc-question-check" aria-hidden="true">{selected && <IconCheck size={14} />}</span>
                            <span className="cc-choice-text">
                                {label}
                                {description && <span className="cc-choice-desc">{description}</span>}
                            </span>
                        </button>
                    );
                })}
                {question.custom !== false && (
                    <label className="cc-choice cc-choice-form cc-question-other">
                        <input
                            type={question.secret ? 'password' : 'text'}
                            aria-label="Outra resposta"
                            placeholder="Escreva outra resposta…"
                            value={custom}
                            disabled={blocked}
                            onChange={(event) => {
                                const text = event.target.value;
                                update((answer) => ({ custom: text, choices: question.multiple ? answer.choices : [] }));
                            }}
                        />
                    </label>
                )}
            </div>
            <div className="cc-prompt-foot">
                {step > 0 && <button type="button" className="btn btn-secondary btn-sm" disabled={blocked} onClick={() => setStep(step - 1)}>Voltar</button>}
                <span className="cc-grow" />
                <button type="submit" className="btn btn-primary btn-sm" disabled={blocked || (!choices.length && !custom.trim())}>
                    {submitting ? 'Enviando…' : isLast ? 'Enviar resposta' : 'Próxima pergunta'}
                </button>
            </div>
        </form>
    );
}
