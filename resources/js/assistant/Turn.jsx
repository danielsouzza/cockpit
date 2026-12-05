import { Link } from '@inertiajs/react';
import * as Popover from '@radix-ui/react-popover';
import { Fragment, useState } from 'react';
import { elapsed, stepRunning } from './useConversation';

/* Ícones (traço, herdam a cor). */
const Svg = ({ children, size = 13 }) => (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
        {children}
    </svg>
);
export const PlayIcon = () => <Svg><path d="M7 4.5v15l12-7.5z" fill="currentColor" stroke="none" /></Svg>;
export const PauseIcon = () => <Svg><path d="M8 5v14M16 5v14" /></Svg>;
export const StopIcon = () => <Svg><rect x="6" y="6" width="12" height="12" rx="1.5" fill="currentColor" stroke="none" /></Svg>;
export const ReplayIcon = () => <Svg><path d="M3 12a9 9 0 1 0 3-6.7L3 8" /><path d="M3 3v5h5" /></Svg>;
export const SpeakerIcon = ({ muted }) => (
    <Svg size={14}>
        <path d="M11 5 6 9H3v6h3l5 4z" />
        {muted ? <path d="m16 9 5 6M21 9l-5 6" /> : <path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13" />}
    </Svg>
);

export const BellIcon = ({ off }) => (
    <Svg size={14}>
        <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.94 1.94 0 0 0 3.4 0" />
        {off && <path d="m3 3 18 18" />}
    </Svg>
);

/**
 * Markdown mínimo da resposta, montado em elementos (nada de innerHTML):
 * parágrafos, listas, títulos, blocos de código, `código` e **negrito**.
 */
function inline(text) {
    return text.split(/(`[^`]+`|\*\*[^*]+\*\*)/g).map((part, i) => {
        if (part.startsWith('`') && part.endsWith('`') && part.length > 1) return <code key={i}>{part.slice(1, -1)}</code>;
        if (part.startsWith('**') && part.endsWith('**') && part.length > 3) return <strong key={i}>{part.slice(2, -2)}</strong>;
        return <Fragment key={i}>{part}</Fragment>;
    });
}

export function ReplyText({ text }) {
    const blocks = [];
    const lines = String(text ?? '').replace(/\r/g, '').split('\n');
    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        if (line.startsWith('```')) {
            const code = [];
            while (++i < lines.length && !lines[i].startsWith('```')) code.push(lines[i]);
            blocks.push(<pre key={blocks.length}>{code.join('\n')}</pre>);
        } else if (/^\s*([-*•]|\d+[.)])\s+/.test(line)) {
            const items = [];
            const ordered = /^\s*\d/.test(line);
            for (; i < lines.length && /^\s*([-*•]|\d+[.)])\s+/.test(lines[i]); i++) items.push(lines[i].replace(/^\s*([-*•]|\d+[.)])\s+/, ''));
            i--;
            const List = ordered ? 'ol' : 'ul';
            blocks.push(<List key={blocks.length}>{items.map((item, j) => <li key={j}>{inline(item)}</li>)}</List>);
        } else if (/^#{1,6}\s/.test(line)) {
            blocks.push(<p key={blocks.length} className="assistant-md-h">{inline(line.replace(/^#+\s*/, ''))}</p>);
        } else if (line.trim() !== '') {
            const para = [line];
            while (i + 1 < lines.length && lines[i + 1].trim() !== '' && !/^(```|#{1,6}\s|\s*([-*•]|\d+[.)])\s+)/.test(lines[i + 1])) para.push(lines[++i]);
            blocks.push(<p key={blocks.length}>{inline(para.join(' '))}</p>);
        }
    }
    return <div className="assistant-md">{blocks}</div>;
}

/** Fala desta resposta: tocando → Pausar/Retomar, Parar e a barra; senão "Ouvir de novo". */
function SpeechControls({ turn, speech, controls, onReplay }) {
    const mine = speech.status !== 'idle' && speech.key === turn.doneKey;

    if (!mine) {
        return (
            <div className="assistant-speech">
                <button type="button" className="assistant-chip" onClick={() => onReplay(turn)} title="Ouvir de novo">
                    <ReplayIcon /> Ouvir de novo
                </button>
            </div>
        );
    }

    if (speech.status === 'preparing') {
        return (
            <div className="assistant-speech">
                <span className="assistant-spinner" /> <span className="assistant-muted">Preparando voz…</span>
                <button type="button" className="assistant-icon-btn" onClick={controls.stop} title="Parar" aria-label="Parar"><StopIcon /></button>
            </div>
        );
    }

    const paused = speech.status === 'paused';
    return (
        <div className="assistant-speech">
            <button type="button" className="assistant-icon-btn" onClick={paused ? controls.resume : controls.pause} title={paused ? 'Retomar' : 'Pausar'} aria-label={paused ? 'Retomar' : 'Pausar'}>
                {paused ? <PlayIcon /> : <PauseIcon />}
            </button>
            <button type="button" className="assistant-icon-btn" onClick={controls.stop} title="Parar" aria-label="Parar"><StopIcon /></button>
            <div
                className="assistant-progress"
                data-seek={speech.canSeek ? '' : undefined}
                role={speech.canSeek ? 'slider' : 'progressbar'}
                aria-label="Andamento da fala"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(speech.progress * 100)}
                tabIndex={speech.canSeek ? 0 : undefined}
                onClick={(e) => {
                    if (!speech.canSeek) return;
                    const box = e.currentTarget.getBoundingClientRect();
                    controls.seek((e.clientX - box.left) / box.width);
                }}
                onKeyDown={(e) => {
                    if (!speech.canSeek) return;
                    if (e.key === 'ArrowRight') controls.seek(speech.progress + 0.05);
                    if (e.key === 'ArrowLeft') controls.seek(speech.progress - 0.05);
                }}
            >
                <span style={{ width: `${Math.round(speech.progress * 1000) / 10}%` }} />
            </div>
            {paused && <span className="assistant-muted">Pausado</span>}
        </div>
    );
}

function Steps({ turn }) {
    return (
        <ol className="assistant-steps">
            {turn.steps.map((step, i) => (
                <li key={`${step.at}-${i}`} data-running={stepRunning(turn, i) ? '' : undefined}>
                    {step.thinking && <p className="assistant-step-thinking">{step.thinking}</p>}
                    {step.narration && <p className="assistant-step-narration">{step.narration}</p>}
                    <div className="assistant-step-line">
                        <span className="assistant-step-mark" />
                        <span>{step.label}</span>
                    </div>
                    {step.detail && <Detail text={step.detail} />}
                </li>
            ))}
            {turn.status === 'working' && turn.activity === 'Pensando…' && (
                <li data-running="">
                    <div className="assistant-step-line">
                        <span className="assistant-step-mark" />
                        <span className="assistant-muted">Pensando…</span>
                    </div>
                </li>
            )}
        </ol>
    );
}

function Detail({ text }) {
    const [full, setFull] = useState(false);
    const long = text.length > 160;
    return (
        <pre className="assistant-step-detail">
            {full || !long ? text : `${text.slice(0, 160)}…`}
            {long && (
                <button type="button" className="assistant-link" onClick={() => setFull((f) => !f)}>
                    {full ? ' menos' : ' mais'}
                </button>
            )}
        </pre>
    );
}

const STATUS_TEXT = {
    sending: 'Enviando…',
    queued: 'Na fila: ele vê depois do pedido atual',
    interrupted: 'Interrompido',
};

/**
 * Um turno, compacto: o que você disse; enquanto ele trabalha, uma linha
 * com o passo atual e o tempo ("ver mais" abre os passos); depois, a
 * resposta e a fala dela.
 */
export default function Turn({ turn, now, speech, controls, onReplay, onInterrupt, compact = false }) {
    const [open, setOpen] = useState(false);
    const working = turn.status === 'working';
    const steps = turn.steps.length;
    const took = elapsed(turn.startedAt, working ? now : (turn.endedAt ?? now));

    return (
        <article className="assistant-turn" data-status={turn.status} data-compact={compact ? '' : undefined}>
            {turn.notice ? (
                <p className="assistant-notice">
                    <span className="assistant-notice-tag">Aviso</span> {turn.you}
                </p>
            ) : (
                turn.you && <p className="assistant-you">{turn.you}</p>
            )}

            {working && (
                <div className="assistant-live">
                    <span className="assistant-spinner" />
                    <span className="assistant-live-text">{turn.activity ?? 'Pensando…'}</span>
                    <span className="assistant-muted">· {took}</span>
                    <span className="assistant-spacer" />
                    {(steps > 0 || turn.activity) && (
                        <button type="button" className="assistant-link" onClick={() => setOpen((o) => !o)} aria-expanded={open}>
                            {open ? 'ver menos' : 'ver mais'}
                        </button>
                    )}
                    {onInterrupt && (
                        <button type="button" className="assistant-chip assistant-danger" onClick={onInterrupt} title="Para o que ele está fazendo (Esc no terminal dele)">
                            Interromper
                        </button>
                    )}
                </div>
            )}

            {STATUS_TEXT[turn.status] && <p className="assistant-muted assistant-status">{STATUS_TEXT[turn.status]}</p>}
            {turn.status === 'error' && <p className="assistant-error">{turn.error}</p>}

            {!working && steps > 0 && (
                <button type="button" className="assistant-link assistant-steps-summary" onClick={() => setOpen((o) => !o)} aria-expanded={open}>
                    {steps} {steps === 1 ? 'passo' : 'passos'}
                    {took && ` · ${took}`} · {open ? 'esconder' : 'ver'}
                </button>
            )}

            {open && <Steps turn={turn} />}

            {turn.reply && (
                <>
                    <div className="assistant-reply-box">
                        <ReplyText text={turn.reply} />
                    </div>
                    <SpeechControls turn={turn} speech={speech} controls={controls} onReplay={onReplay} />
                </>
            )}
        </article>
    );
}

/** "Em andamento": tarefas que ele mandou pros projetos, ao vivo. */
/** Tarefas que o assistente mandou pros projetos: dropdown no cabeçalho (estilo do seletor de frentes). */
export function TasksMenu({ tasks, crons = [], onStopCron, now }) {
    const [open, setOpen] = useState(false);
    if (!tasks.length && !crons.length) return null;
    const waiting = tasks.some((t) => t.status === 'needs_input');
    const running = tasks.some((t) => t.status === 'running');
    return (
        <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Trigger asChild>
                <button type="button" className="assistant-head-btn assistant-tasks-btn" title="Tarefas em andamento">
                    <span className="assistant-dot" data-phase={waiting ? 'paused' : running ? 'thinking' : 'idle'} />
                    {[tasks.length && `${tasks.length} em andamento`, crons.length && `${crons.length} ${crons.length === 1 ? 'agendado' : 'agendados'}`].filter(Boolean).join(' · ')}
                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" aria-hidden="true"><path d="M6 9l6 6 6-6" /></svg>
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="start" sideOffset={8} collisionPadding={12} className="flyout assistant-tasks-flyout">
                    {tasks.length > 0 && (
                        <div className="flyout-head">
                            <span className="flyout-title">Em andamento</span>
                        </div>
                    )}
                    <div className="flyout-body">
                        {tasks.map((task) => (
                            <Link
                                key={task.id}
                                className="front-item assistant-task-item"
                                href={task.project ? route('projects.show', task.project.id) : '#'}
                                onClick={() => setOpen(false)}
                                title={task.instruction}
                            >
                                <span className="assistant-dot" data-phase={task.status === 'running' ? 'thinking' : task.status === 'needs_input' ? 'paused' : 'idle'} />
                                <span className="front-item-text">
                                    <span className="front-item-name">#{task.id} {task.project?.name ?? 'projeto'}</span>
                                    <span className="assistant-task-meta">
                                        {task.status === 'needs_input' ? 'esperando você' : (task.activity ?? (task.status === 'running' ? 'trabalhando' : 'na fila'))} · {elapsed(new Date(task.created_at).getTime(), now)}
                                    </span>
                                    {task.instruction && <span className="assistant-task-instr">{task.instruction}</span>}
                                </span>
                            </Link>
                        ))}
                        {crons.length > 0 && (
                            <>
                                <div className="flyout-head">
                                    <span className="flyout-title">Agendados pelo assistente</span>
                                </div>
                                {crons.map((cron) => (
                                    <div key={cron.id} className="front-item assistant-task-item" title={cron.prompt}>
                                        <span className="assistant-dot" data-phase={cron.stopping ? 'paused' : 'idle'} />
                                        <span className="front-item-text">
                                            <span className="front-item-name">{cron.human}</span>
                                            <span className="assistant-task-meta">
                                                {cron.stopping ? 'parando…' : cron.recurring ? `repete${cron.fired ? ` · disparou ${cron.fired}x` : ''}` : 'uma vez'}
                                            </span>
                                            {cron.prompt && <span className="assistant-task-instr">{cron.prompt}</span>}
                                        </span>
                                        {!cron.stopping && onStopCron && (
                                            <button type="button" className="assistant-head-btn" onClick={() => onStopCron(cron.id)} title="Pedir ao assistente pra apagar este agendamento">
                                                Parar
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </>
                        )}
                    </div>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
