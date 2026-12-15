import { deliveryShortcut } from './promptDelivery';
import { skillPrompt } from './skillPrompt';
import SkillPicker from './SkillPicker';
import { claudeDictationSupported, useClaudeDictation } from '@/assistant/useClaudeDictation';
import * as Popover from '@radix-ui/react-popover';
import { useEffect, useMemo, useRef, useState } from 'react';
import { IconAt, IconBolt, IconBrain, IconCheck, IconCode, IconFile, IconHand, IconMic, IconPlan, IconPlus, IconRocket, IconSend, IconSlash, IconStop } from './icons';

export const MODES = [
    { value: 'default', label: 'Manual', desc: 'Pergunta antes de editar e da maioria dos comandos', icon: IconHand },
    { value: 'acceptEdits', label: 'Editar automaticamente', desc: 'Edita e apaga arquivos do projeto sem perguntar', icon: IconCode },
    { value: 'plan', label: 'Plano', desc: 'Explora o código e apresenta um plano antes de editar', icon: IconPlan },
    { value: 'auto', label: 'Auto', desc: 'Roda o que julga de baixo risco, bloqueia o resto e quase não pergunta', icon: IconBolt },
];

export const EFFORTS = [
    { value: 'minimal', label: 'Mínimo' },
    { value: 'low', label: 'Baixo' },
    { value: 'medium', label: 'Médio' },
    { value: 'high', label: 'Alto' },
    { value: 'xhigh', label: 'Extra' },
    { value: 'max', label: 'Máximo' },
];

export function effortLabel(value) {
    return EFFORTS.find((e) => e.value === value)?.label ?? value ?? 'Padrão';
}

/** O init traz o id completo (claude-opus-5-5); a lista, apelidos (opus). */
export function currentModel(state) {
    const id = state?.model;
    const models = state?.models ?? [];
    if (!id) return models.find((m) => m.value === 'default') ?? null;
    return models.find((m) => m.value === id || m.resolvedModel === id) ?? { value: id, displayName: prettyModel(id) };
}

function prettyModel(id) {
    const m = id.match(/claude-([a-z]+)-(\d+)-(\d+)/);
    return m ? `${m[1][0].toUpperCase()}${m[1].slice(1)} ${m[2]}.${m[3]}` : id;
}

function modelChipName(state) {
    const m = currentModel(state);
    if (!m) return 'Modelo';
    if (m.value === 'default') {
        if (state?.model) return prettyModel(state.model);
        // "Opus 5.5 · Best for…": o modelo por trás do Default.
        const real = m.description?.split('·')[0]?.trim();
        if (real) return real;
    }
    return (m.displayName ?? m.value).replace(/\s*\(.*\)$/, '');
}

export default function Composer({
    state, send, rpc, promptQueue, livePrompt, sections = [], busy, disabled, submitDisabled, dictateUrl, inputRef: externalRef, onEscape,
    placeholder = 'Peça ao Claude…', modes = MODES, claudeControls = true, onDictationError, initialText = '', onAttachmentError, onDraftChange, agentPicker,
}) {
    const [text, setText] = useState(initialText);
    useEffect(() => {
        onDraftChange?.(text);
    }, [text, onDraftChange]);
    const [skills, setSkills] = useState([]);
    const [loadingSkill, setLoadingSkill] = useState(false);
    const [attachments, setAttachments] = useState([]);
    const [menu, setMenu] = useState(null); // { kind: 'slash' | 'mention', query }
    const [active, setActive] = useState(0);
    const [files, setFiles] = useState([]);
    const localRef = useRef(null);
    const inputRef = externalRef ?? localRef;
    const fileRef = useRef(null);

    const dictation = useClaudeDictation({
        url: dictateUrl,
        onFinal: (t) => setText((cur) => (cur ? `${cur.replace(/\s+$/, '')} ${t}` : t)),
        onError: onDictationError,
    });

    // Menu "/" e "@" a partir do texto antes do cursor.
    const syncMenu = (value, caret) => {
        const before = value.slice(0, caret);
        const slash = before.match(/^\/([^\s]*)$/);
        if (slash && sections.length) return setMenu({ kind: 'slash', query: slash[1].toLowerCase() });
        const at = before.match(/(?:^|\s)@([^\s]*)$/);
        if (at && claudeControls) return setMenu({ kind: 'mention', query: at[1] });
        setMenu(null);
    };

    useEffect(() => setActive(0), [menu?.kind, menu?.query]);

    useEffect(() => {
        if (menu?.kind !== 'mention') return undefined;
        const t = setTimeout(() => rpc('list_files', { query: menu.query }).then(setFiles).catch(() => setFiles([])), 120);
        return () => clearTimeout(t);
    }, [menu?.kind, menu?.query, rpc]);

    const slashItems = useMemo(() => {
        if (menu?.kind !== 'slash') return [];
        const q = menu.query;
        return sections
            .map((s) => ({ ...s, items: s.items.filter((i) => !q || i.label.toLowerCase().includes(q) || i.id?.includes(q) || i.search?.includes(q)).filter((i) => q || !i.filterOnly) }))
            .filter((s) => s.items.length);
    }, [menu, sections]);

    const flat = menu?.kind === 'slash' ? slashItems.flatMap((s) => s.items) : menu?.kind === 'mention' ? files : [];

    const closeMenu = () => setMenu(null);

    const runItem = (item) => {
        if (item.insert) {
            setText(item.insert);
            closeMenu();
            requestAnimationFrame(() => inputRef.current?.focus());
            return;
        }
        if (!item.keepOpen) {
            setText('');
            closeMenu();
        }
        item.run?.();
    };

    const pickFile = (file) => {
        const el = inputRef.current;
        const caret = el?.selectionStart ?? text.length;
        const before = text.slice(0, caret).replace(/@[^\s]*$/, `@${file} `);
        setText(before + text.slice(caret));
        closeMenu();
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(before.length, before.length);
        });
    };

    const sending = useRef(false);
    const hasContent = Boolean(text.trim() || attachments.length);
    const submit = async (delivery = 'live') => {
        const value = text.trim();
        if ((!value && !attachments.length) || disabled || submitDisabled) return;
        if (loadingSkill || sending.current) return;
        const promptText = skillPrompt(value, skills);
        sending.current = true;
        try {
            const result = await send({
                type: 'prompt', text: promptText, queued: delivery === 'queue',
                preview: (value || attachments[0]?.name || 'Anexo').slice(0, 100),
                attachments: attachments.map(({ kind, mime, data, name }) => ({ kind, mime, data, name })),
            });
            if (result === false) return;
        } finally {
            sending.current = false;
        }
        if (skills.length && !value.startsWith('/')) {
            setSkills((current) => current.filter((item) => !skills.includes(item)));
        }
        setText((current) => current === text ? '' : current);
        setAttachments((current) => current.filter((attachment) => !attachments.includes(attachment)));
        closeMenu();
    };

    const onKeyDown = (e) => {
        const delivery = busy && hasContent && !e.nativeEvent.isComposing && deliveryShortcut(e);
        if (delivery && (livePrompt || delivery === 'queue')) {
            e.preventDefault();
            if (!e.repeat) submit(delivery);
            return;
        }
        if (menu && flat.length) {
            if (e.key === 'ArrowDown') { e.preventDefault(); return setActive((i) => (i + 1) % flat.length); }
            if (e.key === 'ArrowUp') { e.preventDefault(); return setActive((i) => (i - 1 + flat.length) % flat.length); }
            if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                return menu.kind === 'mention' ? pickFile(flat[active]) : runItem(flat[active]);
            }
        }
        if (e.key === 'Escape') {
            if (menu) { e.preventDefault(); return closeMenu(); }
            if (busy) { e.preventDefault(); return send({ type: 'interrupt' }); }
            onEscape?.();
        }
        if (modes.length && e.key === 'Tab' && e.shiftKey) {
            e.preventDefault();
            const i = modes.findIndex((m) => m.value === state?.permissionMode);
            rpc('set_mode', { mode: modes[(i + 1) % modes.length].value }).catch(() => {});
            return;
        }
        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
            e.preventDefault();
            submit();
        }
    };

    const addFiles = (list) => {
        for (const file of list) {
            const kind = file.type.startsWith('image/') ? 'image' : file.type === 'application/pdf' ? 'pdf' : 'text';
            const allowed = currentModel(state)?.attachments ?? state?.capabilities?.attachments;
            if (allowed && !allowed.includes(kind)) {
                onAttachmentError?.('Anexo incompatível com o agente ou modelo.');
                continue;
            }
            if (kind === 'text' && file.size > 1024 * 1024) continue;
            const reader = new FileReader();
            reader.onload = () => {
                const result = reader.result;
                const data = kind === 'text' ? result : result.split(',')[1];
                setAttachments((a) => [...a, { kind, mime: file.type, data, name: file.name, url: kind === 'image' ? result : null }]);
            };
            kind === 'text' ? reader.readAsText(file) : reader.readAsDataURL(file);
        }
    };

    const onPaste = (e) => {
        const pasted = Array.from(e.clipboardData?.files ?? []);
        if (!pasted.length) {
            for (const item of e.clipboardData?.items ?? []) {
                if (item.kind === 'file') {
                    const file = item.getAsFile();
                    if (file) pasted.push(file);
                }
            }
        }
        if (!pasted.length) return;
        e.preventDefault();
        addFiles(pasted);
    };

    // Altura acompanha o texto. Quadro escondido (scrollHeight 0) não mede:
    // mede de novo quando aparece ou muda de largura.
    useEffect(() => {
        const el = inputRef.current;
        if (!el) return undefined;
        const fit = () => {
            if (!el.clientWidth) return;
            el.style.height = 'auto';
            if (el.scrollHeight) el.style.height = `${Math.min(el.scrollHeight, 260)}px`;
        };
        fit();
        const ro = new ResizeObserver(fit);
        ro.observe(el);
        return () => ro.disconnect();
    }, [text, inputRef]);

    const startSlash = () => {
        setText('/');
        setMenu({ kind: 'slash', query: '' });
        requestAnimationFrame(() => inputRef.current?.focus());
    };

    // Ações do menu que precisam do composer.
    useEffect(() => {
        const el = inputRef.current;
        if (!el) return undefined;
        const attach = () => fileRef.current?.click();
        const mention = () => {
            setText((t) => `${t}${t && !t.endsWith(' ') ? ' ' : ''}@`);
            setMenu({ kind: 'mention', query: '' });
            requestAnimationFrame(() => el.focus());
        };
        el.addEventListener('cc:attach', attach);
        if (claudeControls) el.addEventListener('cc:mention', mention);
        return () => {
            el.removeEventListener('cc:attach', attach);
            el.removeEventListener('cc:mention', mention);
        };
    }, [inputRef, claudeControls]);

    const mode = modes.find((m) => m.value === state?.permissionMode) ?? modes[0];
    let flatIndex = -1;

    return (
        <div className="cc-composer-wrap">
            {menu?.kind === 'slash' && slashItems.length > 0 && (
                <div className="cc-menu" role="listbox">
                    {slashItems.map((section) => (
                        <div key={section.title} className="cc-menu-section">
                            <div className="cc-menu-title">{section.title}</div>
                            {section.items.map((item) => {
                                flatIndex += 1;
                                const index = flatIndex;
                                return (
                                    <MenuItem
                                        key={`${section.title}-${item.id ?? item.label}`}
                                        item={item}
                                        active={index === active}
                                        onHover={() => setActive(index)}
                                        onRun={() => runItem(item)}
                                    />
                                );
                            })}
                        </div>
                    ))}
                </div>
            )}
            {menu?.kind === 'mention' && (
                <div className="cc-menu" role="listbox">
                    <div className="cc-menu-title">Arquivos</div>
                    {files.length === 0 && <div className="cc-menu-empty">Nenhum arquivo</div>}
                    {files.map((f, i) => (
                        <button key={f} type="button" className="cc-menu-item" data-active={i === active ? '' : undefined} onMouseEnter={() => setActive(i)} onMouseDown={(e) => { e.preventDefault(); pickFile(f); }}>
                            <IconFile size={14} />
                            <span className="cc-menu-label">{f.split('/').pop()}</span>
                            <span className="cc-menu-hint">{f}</span>
                        </button>
                    ))}
                </div>
            )}

            {promptQueue?.count > 0 && (
                <div className="cc-prompt-queue">
                    <span role="status">{promptQueue.failed ? 'Falha no envio' : 'Na fila'} ({promptQueue.count}) · {promptQueue.preview}</span>
                    {promptQueue.failed && <button type="button" onClick={promptQueue.retry}>Tentar novamente</button>}
                    {!promptQueue.dispatching && <button type="button" onClick={promptQueue.remove}>Remover primeiro</button>}
                </div>
            )}
            {busy && hasContent && (
                <div className="cc-delivery" role="group" aria-label="Envio durante a execução">
                    {livePrompt && (
                        <button type="button" disabled={disabled || submitDisabled || loadingSkill}
                            aria-keyshortcuts="Control+x" onClick={() => submit()}>
                            Enviar agora <kbd>Ctrl+X</kbd>
                        </button>
                    )}
                    <button type="button" disabled={disabled || submitDisabled || loadingSkill}
                        aria-keyshortcuts="Control+s" onClick={() => submit('queue')}>
                        Na fila <kbd>Ctrl+S</kbd>
                    </button>
                </div>
            )}
            <div className="cc-composer" data-disabled={disabled ? '' : undefined} data-listening={dictation.listening ? '' : undefined}>
                {attachments.length > 0 && (
                    <div className="cc-attachments">
                        {attachments.map((a, i) => (
                            <button key={i} type="button" className="cc-attachment" title="Remover" onClick={() => setAttachments((list) => list.filter((_, j) => j !== i))}>
                                {a.url ? <img src={a.url} alt="" /> : <IconFile size={14} />}
                                <span>{a.name}</span>
                            </button>
                        ))}
                    </div>
                )}
                {(dictation.listening || dictation.finalizing) && (
                    <div className="cc-transcript">{dictation.transcript || (dictation.listening ? 'Ouvindo…' : 'Finalizando…')}</div>
                )}
                <textarea
                    ref={inputRef}
                    autoFocus={Boolean(initialText)}
                    className="cc-input"
                    rows={1}
                    value={text}
                    disabled={disabled}
                    placeholder={disabled ? 'Conectando…' : placeholder}
                    onChange={(e) => {
                        setText(e.target.value);
                        syncMenu(e.target.value, e.target.selectionStart);
                    }}
                    onKeyDown={onKeyDown}
                    onPaste={onPaste}
                    onBlur={() => setTimeout(closeMenu, 120)}
                />
                <input ref={fileRef} type="file" multiple hidden onChange={(e) => { addFiles(Array.from(e.target.files ?? [])); e.target.value = ''; }} />

                <div className="cc-footer">
                    <SkillPicker selected={skills} setSelected={setSkills} pending={loadingSkill} setPending={setLoadingSkill} disabled={disabled} />
                    <Popover.Root>
                        <Popover.Trigger asChild>
                            <button type="button" className="cc-icon-btn" title="Adicionar"><IconPlus /></button>
                        </Popover.Trigger>
                        <Popover.Portal>
                            <Popover.Content className="cc-pop" side="top" align="start" sideOffset={8}>
                                <Popover.Close asChild>
                                    <button type="button" className="cc-pop-item" onClick={() => fileRef.current?.click()}><IconFile size={15} /> Anexar arquivo</button>
                                </Popover.Close>
                                {claudeControls && <Popover.Close asChild>
                                    <button type="button" className="cc-pop-item" onClick={() => inputRef.current?.dispatchEvent(new Event('cc:mention'))}><IconAt size={15} /> Mencionar arquivo do projeto</button>
                                </Popover.Close>}
                            </Popover.Content>
                        </Popover.Portal>
                    </Popover.Root>
                    {sections.length > 0 && <button type="button" className="cc-icon-btn" title="Comandos" onClick={startSlash}><IconSlash /></button>}

                    {agentPicker}
                    <ModelPopover state={state} rpc={rpc} claudeControls={claudeControls} />

                    <span className="cc-grow" />

                    {claudeDictationSupported && dictateUrl && (
                        <button
                            type="button"
                            className="cc-icon-btn"
                            data-on={dictation.listening ? '' : undefined}
                            title={dictation.listening ? 'Parar de gravar' : 'Falar'}
                            onClick={() => (dictation.listening ? dictation.stop() : dictation.start())}
                        >
                            <IconMic />
                        </button>
                    )}

                    {modes.length > 0 && <ModePopover state={state} rpc={rpc} mode={mode} modes={modes} claudeControls={claudeControls} />}

                    {busy && !hasContent ? (
                        <button type="button" className="cc-send" data-stop="" title="Parar (Esc)" onClick={() => send({ type: 'interrupt' })}><IconStop /></button>
                    ) : (
                        <button type="button" className="cc-send" title="Enviar (Enter)" disabled={disabled || loadingSkill || submitDisabled || (!text.trim() && !attachments.length)} onClick={() => submit()}><IconSend /></button>
                    )}
                </div>
            </div>
        </div>
    );
}

function MenuItem({ item, active, onHover, onRun }) {
    return (
        <div
            className="cc-menu-item"
            role="option"
            aria-selected={active}
            data-active={active ? '' : undefined}
            data-muted={item.disabled ? '' : undefined}
            onMouseEnter={onHover}
            onMouseDown={(e) => {
                if (e.target.closest('.cc-effort, .cc-switch')) return;
                e.preventDefault();
                if (!item.disabled) onRun();
            }}
        >
            <span className="cc-menu-label">
                {item.label}
                {item.suffix && <span className="cc-dim"> ({item.suffix})</span>}
            </span>
            {item.hint && <span className="cc-menu-hint">{item.hint}</span>}
            {item.control}
        </div>
    );
}

export function Switch({ on, onChange, disabled }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={on}
            className="cc-switch"
            data-on={on ? '' : undefined}
            disabled={disabled}
            onMouseDown={(e) => e.preventDefault()}
            onClick={(e) => {
                e.stopPropagation();
                onChange(!on);
            }}
        >
            <span />
        </button>
    );
}

/** Trilho com entalhes, arrastável. Primeira posição = Padrão (sem nível fixo). */
export function EffortSlider({ value, levels, onChange }) {
    const steps = [{ value: null, label: 'Padrão' }, ...(levels?.map((level) => ({ value: level, label: effortLabel(level) })) ?? EFFORTS.filter(({ value }) => !['minimal', 'max'].includes(value)))];
    const index = Math.max(0, steps.findIndex((e) => e.value === (value ?? null)));
    const dragging = useRef(undefined);
    const ratio = (i) => (steps.length > 1 ? i / (steps.length - 1) : 0);
    const at = (r) => `calc(var(--inset) + ${r} * (100% - var(--thumb) - 2 * var(--inset)))`;

    const pick = (i) => {
        const step = steps[Math.max(0, Math.min(steps.length - 1, i))];
        if (step && step.value !== (value ?? null)) onChange(step.value);
    };
    const fromPointer = (e) => {
        const box = e.currentTarget.getBoundingClientRect();
        return Math.round(Math.max(0, Math.min(1, (e.clientX - box.left) / box.width)) * (steps.length - 1));
    };

    return (
        <button
            type="button"
            className="cc-effort"
            role="slider"
            aria-label="Esforço"
            aria-valuemin={0}
            aria-valuemax={steps.length - 1}
            aria-valuenow={index}
            aria-valuetext={steps[index].label}
            title={steps[index].label}
            data-default={index === 0 ? '' : undefined}
            onMouseDown={(e) => e.preventDefault()}
            onClick={(e) => e.stopPropagation()}
            onPointerDown={(e) => {
                if (e.button !== 0) return;
                e.stopPropagation();
                e.currentTarget.setPointerCapture(e.pointerId);
                dragging.current = fromPointer(e);
                pick(dragging.current);
            }}
            onPointerMove={(e) => {
                if (dragging.current === undefined) return;
                const i = fromPointer(e);
                if (i === dragging.current) return;
                dragging.current = i;
                pick(i);
            }}
            onPointerUp={() => (dragging.current = undefined)}
            onPointerCancel={() => (dragging.current = undefined)}
            onLostPointerCapture={() => (dragging.current = undefined)}
            onKeyDown={(e) => {
                const delta = { ArrowRight: 1, ArrowUp: 1, ArrowLeft: -1, ArrowDown: -1 }[e.key];
                if (delta === undefined) return;
                e.preventDefault();
                e.stopPropagation();
                pick(index + delta);
            }}
        >
            <span className="cc-effort-fill" style={{ width: `calc(${at(ratio(index))} + var(--thumb) + var(--inset))` }} />
            {steps.map((s, i) => (
                <span key={s.label} className="cc-effort-notch" data-passed={i < index ? '' : undefined} style={{ left: `calc(${at(ratio(i))} + var(--thumb) / 2)` }} />
            ))}
            <span className="cc-effort-thumb" style={{ left: at(ratio(index)) }} />
        </button>
    );
}

function ModelPopover({ state, rpc, claudeControls }) {
    const model = currentModel(state);
    const levels = model?.supportedEffortLevels;
    const showEffort = claudeControls || (state?.capabilities?.effort && levels?.length > 0);
    return (
        <Popover.Root>
            <Popover.Trigger asChild>
                <button type="button" className="cc-chip" title={showEffort ? 'Modelo e esforço' : 'Modelo'}>
                    <span>{modelChipName(state)}</span>
                    {showEffort && model?.supportsEffort !== false && <span className="cc-dim">{effortLabel(state?.effort)}</span>}
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content className="cc-pop cc-pop-wide cc-pop-models" side="top" align="start" sideOffset={8} collisionPadding={8}>
                    <div className="cc-pop-title">Modelo</div>
                    <div className="cc-pop-scroll">
                    {!claudeControls && !state?.models?.length && <div className="cc-menu-empty">Nenhum modelo disponível</div>}
                    {(state?.models ?? []).map((m) => (
                        <Popover.Close asChild key={m.value}>
                            <button type="button" className="cc-pop-item cc-pop-rich" onClick={() => rpc('set_model', { model: m.value === 'default' ? null : m.value }).catch(() => {})}>
                                <span className="cc-pop-text">
                                    <span>{m.displayName}</span>
                                    {m.description && <span className="cc-pop-desc">{m.description}</span>}
                                </span>
                                {model?.value === m.value && <IconCheck size={15} />}
                            </button>
                        </Popover.Close>
                    ))}
                    </div>
                    {showEffort && <>
                        <div className="cc-pop-sep" />
                        <div className="cc-pop-row">
                            <span>Esforço <span className="cc-dim">({effortLabel(state?.effort)})</span></span>
                            <EffortSlider value={state?.effort} levels={levels} onChange={(level) => rpc('set_effort', { level }).catch(() => {})} />
                        </div>
                    </>}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

function ModePopover({ state, rpc, mode, modes, claudeControls }) {
    const Icon = mode.icon;
    return (
        <Popover.Root>
            <Popover.Trigger asChild>
                <button type="button" className="cc-mode-btn" data-mode={mode.value} title="Modo (Shift+Tab)">
                    <Icon size={15} /> {mode.label === 'Editar automaticamente' ? 'Editar' : mode.label}
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content className="cc-pop cc-pop-wide" side="top" align="end" sideOffset={8} collisionPadding={8}>
                    <div className="cc-pop-title">
                        Modos <span className="cc-kbd-hint"><kbd>⇧</kbd> + <kbd>tab</kbd> pra alternar</span>
                    </div>
                    {modes.map((m) => {
                        const MIcon = m.icon;
                        return (
                            <Popover.Close asChild key={m.value}>
                                <button type="button" className="cc-pop-item cc-pop-rich" data-active={m.value === mode.value ? '' : undefined} onClick={() => rpc('set_mode', { mode: m.value }).catch(() => {})}>
                                    <MIcon size={17} />
                                    <span className="cc-pop-text">
                                        <span>{m.label}</span>
                                        <span className="cc-pop-desc">{m.desc}</span>
                                    </span>
                                    {m.value === mode.value && <IconCheck size={15} />}
                                </button>
                            </Popover.Close>
                        );
                    })}
                    {claudeControls && <>
                        <div className="cc-pop-sep" />
                        <div className="cc-pop-row">
                            <span><IconBrain size={16} /> Esforço <span className="cc-dim">({effortLabel(state?.effort)})</span></span>
                            <EffortSlider value={state?.effort} levels={currentModel(state)?.supportedEffortLevels} onChange={(level) => rpc('set_effort', { level }).catch(() => {})} />
                        </div>
                        <div className="cc-pop-row">
                            <span><IconBrain size={16} /> Thinking</span>
                            <Switch on={state?.thinking !== false} onChange={(on) => rpc('set_thinking', { on }).catch(() => {})} />
                        </div>
                        <div className="cc-pop-row">
                            <span><IconRocket size={16} /> Ultracode</span>
                            <Switch on={Boolean(state?.ultracode)} onChange={(on) => rpc('set_ultracode', { on }).catch(() => {})} />
                        </div>
                    </>}
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
