import { sendLivePrompt } from './promptDelivery';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Composer, { EffortSlider, Switch, currentModel, effortLabel } from './Composer';
import { IconCheck } from './icons';
import {
    AccountPanel,
    CockpitAccountPanel,
    CommandsPanel,
    ExportPanel,
    HooksPanel,
    InstructionsPanel,
    McpPanel,
    CodexMcpPanel,
    MemoryPanel,
    OutputStylePanel,
    Panel,
    PermissionsPanel,
    RewindPanel,
    SessionsPanel,
    StatusPanel,
} from './Panels';
import PermissionPrompt from './PermissionPrompt';
import Timeline, { buildTimeline } from './Timeline';
import { useAgentChat } from './useAgentChat';

import { agentNames } from './AgentPicker';

/**
 * Sessão do `claude` em modo chat — mesmas funções da extensão oficial
 * do VS Code (menu /, modos, esforço, permissões, rewind, MCP…), com a
 * cara do Cockpit. Conta: a do Cockpit (projects.claude-account).
 */
export default function ChatView({ wsUrl, dictateUrl, onNotRunning, onExit, onReady, onDisconnected, project, claudeAccounts, claudeAccount, onAccountSwitched, header, agent = 'claude', account, onContext, initialText, onDraftChange, agentPicker, codexAccounts, onCodexAccountChange, modelPreference, onModelChange, onMeta }) {
    const { items: normalizedItems, history, state, pending, draft, error, setError, send, submit, enqueue, promptQueue, rpc, modes, submitDisabled, disconnected, reconnect } =
        useAgentChat(wsUrl, agent, project, account, { onExit, onNotRunning, onReady, onDisconnected }, modelPreference, onModelChange);
    const versioned = wsUrl?.includes('/v1/');
    const sendMessage = (message) => {
        if (agent !== 'claude' || message.type !== 'prompt') return send(message);
        if (message.queued) return enqueue(message);
        if (versioned && state?.busy && !state.capabilities?.livePrompt) {
            if (message.attachments?.some((file) => file.kind !== 'image')) return enqueue(message);
            return sendLivePrompt(wsUrl, message).catch(() => false).then((ok) => {
                if (!ok) setError('Não foi possível enviar ao Claude. O rascunho foi mantido.');
                return ok;
            });
        }
        return versioned ? submit(message) : send(message);
    };
    const claudeControls = state?.capabilities?.claude ?? agent === 'claude';
    const [panel, setPanel] = useState(null); // { id, ...props }
    const [focus, setFocus] = useState(() => readPref('cc-focus') === '1');
    const inputRef = useRef(null);

    const items = useMemo(() => normalizedItems ?? buildTimeline(history), [normalizedItems, history]);
    const busy = Boolean(state?.busy);
    const locked = (!state?.ready && !disconnected) || busy || pending.length > 0;
    const call = useCallback((op, args) => rpc(op, args).catch((e) => setError(e.message)), [rpc, setError]);

    const toggleFocus = (on) => {
        setFocus(on);
        writePref('cc-focus', on ? '1' : '0');
    };

    const prompt = (text) => sendMessage({ type: 'prompt', text, attachments: [] });
    const open = (id, props = {}) => setPanel({ id, ...props });
    const composerEvent = (name) => inputRef.current?.dispatchEvent(new Event(name));

    const model = currentModel(state);

    // Quem mostra o chat por fora (quadro do Workspace): título da conversa e modelo.
    // O título sai da lista de conversas; relê a cada turno (o primeiro dá nome à conversa).
    const sessionId = state?.sessionId ?? null;
    const ready = Boolean(state?.ready);
    const [title, setTitle] = useState(null);
    useEffect(() => {
        if (!onMeta || agent !== 'claude' || !ready) return undefined;
        if (!sessionId) {
            setTitle(null);
            return undefined;
        }
        let alive = true;
        rpc('list_sessions')
            .then((list) => alive && setTitle(list?.find((c) => c.current)?.title ?? null))
            .catch(() => {});
        return () => {
            alive = false;
        };
    }, [sessionId, ready, busy]);
    const modelName = model?.displayName ?? null;
    useEffect(() => {
        if (ready) onMeta?.({ title, model: modelName });
    }, [title, modelName, ready]);

    const excerpts = useMemo(() => items.flatMap((item) => {
        const text = item.kind === 'user' ? item.text : item.blocks?.filter((block) => block.type === 'text').map((block) => block.text).filter(Boolean).join('\n\n');
        return text?.trim() ? [{ id: item.key, text }] : [];
    }).reverse(), [items]);

    const sections = useMemo(() => {
        const contextActions = [
            { id: 'attach-file', label: 'Anexar arquivo', run: () => composerEvent('cc:attach') },
            ...(onContext && excerpts.length ? [{ id: 'transfer-context', label: 'Usar contexto em outro agente', run: () => onContext(excerpts) }] : []),
        ];
        const cmds = (state?.commands ?? []).map((c) => ({
            id: `cmd-${c.name}`,
            label: `/${c.name}`,
            hint: c.description,
            search: c.name.toLowerCase(),
            insert: `/${c.name} `,
        }));

        if (!claudeControls) return [
            { title: 'Contexto', items: contextActions },
            { title: 'Modo', items: (modes ?? []).filter(({ value }) => !cmds.some(({ id }) => id === `cmd-${value}`)).map(({ value, label }) => ({
                id: value, label: `/${value}`, hint: label, run: () => call('set_mode', { mode: value }),
            })) },
            { title: 'Comandos', items: agent === 'codex'
                ? [{ id: 'mcp', label: '/mcp', hint: 'Servidores MCP e Preview', run: () => open('mcp') }, ...cmds]
                : cmds },
            ...(agent === 'codex' && codexAccounts?.length > 1 && !locked ? [{
                title: 'Configurações',
                items: [{ id: 'account', label: 'Trocar conta', hint: codexAccounts.find(({ id }) => id === account)?.name, run: () => open('codex-account') }],
            }] : []),
        ];
        return [
            {
                title: 'Contexto',
                items: [
                    ...contextActions,
                    { id: 'mention-file', label: 'Mencionar arquivo do projeto', run: () => composerEvent('cc:mention') },
                    { id: 'clear', label: 'Limpar sessão', hint: 'nova conversa', run: () => prompt('/clear') },
                    { id: 'rewind', label: 'Rewind', hint: 'voltar código e conversa', run: () => open('rewind') },
                    { id: 'resume', label: 'Retomar sessão', run: () => open('sessions') },
                    { id: 'compact', label: 'Compactar conversa', run: () => prompt('/compact') },
                    { id: 'export', label: 'Exportar sessão', run: () => open('export') },
                ],
            },
            {
                title: 'Modelo',
                items: [
                    { id: 'model', label: 'Trocar modelo', hint: model?.displayName ?? state?.model ?? '', run: () => open('models') },
                    {
                        id: 'effort',
                        label: 'Esforço',
                        suffix: effortLabel(state?.effort),
                        keepOpen: true,
                        control: <EffortSlider value={state?.effort} levels={model?.supportedEffortLevels} onChange={(level) => call('set_effort', { level })} />,
                    },
                    { id: 'thinking', label: 'Thinking', keepOpen: true, control: <Switch on={state?.thinking !== false} onChange={(on) => call('set_thinking', { on })} />, run: () => call('set_thinking', { on: state?.thinking === false }) },
                    { id: 'ultracode', label: 'Ultracode', keepOpen: true, control: <Switch on={Boolean(state?.ultracode)} onChange={(on) => call('set_ultracode', { on })} />, run: () => call('set_ultracode', { on: !state?.ultracode }) },
                    { id: 'fast', label: 'Modo rápido', keepOpen: true, control: <Switch on={Boolean(state?.fast)} onChange={(on) => call('set_fast', { on })} />, run: () => call('set_fast', { on: !state?.fast }) },
                    { id: 'usage', label: 'Conta e uso', run: () => open('account') },
                ],
            },
            {
                title: 'Personalizar',
                items: [
                    { id: 'output-style', label: 'Estilos de saída', hint: state?.outputStyle, run: () => open('output') },
                    { id: 'mcp', label: 'Servidores MCP', run: () => open('mcp') },
                    { id: 'hooks', label: 'Hooks', run: () => open('hooks') },
                    { id: 'permissions', label: 'Permissões', run: () => open('permissions') },
                    { id: 'status', label: 'Status', run: () => open('status') },
                    { id: 'slash-commands', label: 'Comandos', hint: `${state?.commands?.length ?? 0}`, run: () => open('commands') },
                    { id: 'memory', label: 'Memória', run: () => open('memory') },
                    { id: 'instructions', label: 'Instruções', hint: 'CLAUDE.md', run: () => open('instructions') },
                ],
            },
            { title: 'Comandos', items: cmds },
            {
                title: 'Configurações',
                items: [
                    { id: 'account', label: 'Trocar conta', hint: claudeAccounts?.find((a) => a.id === claudeAccount?.effective_id)?.name ?? state?.account?.email ?? '', run: () => open('cockpit-account') },
                    { id: 'focus', label: 'Visão focada', keepOpen: true, control: <Switch on={focus} onChange={toggleFocus} />, run: () => toggleFocus(!focus) },
                ],
            },
            {
                title: 'Suporte',
                items: [{ id: 'docs', label: 'Documentação', run: () => window.open('https://code.claude.com/docs', '_blank', 'noopener') }],
            },
        ];
    }, [state, model, focus, claudeAccounts, claudeAccount, call, claudeControls, modes, agent, account, codexAccounts, locked, onContext, excerpts]);

    const closePanel = () => {
        setPanel(null);
        requestAnimationFrame(() => inputRef.current?.focus());
    };

    return (
        <div className="cc">
            {header}

            <Timeline items={items} draft={draft} busy={busy && !state?.retry} focus={focus}
                onRewind={claudeControls ? (item) => open('rewind', { target: item }) : undefined}
                empty={<Empty agent={agent} ready={state?.ready} />} />
            {state?.retry && (
                <div className="cc-error" role="status">
                    {state.retry.message}{' '}
                    {Number.isFinite(state.retry.next) && new Date(state.retry.next).toLocaleString('pt-BR')}{' '}
                    <button type="button" className="btn btn-secondary btn-sm" onClick={() => send({ type: 'interrupt' })}>Cancelar tentativa</button>
                </div>
            )}

            {error && (
                <div className="cc-error" role="alert">
                    {error}{' '}
                    {disconnected
                        ? <button type="button" className="btn btn-secondary btn-sm" onClick={reconnect}>Reconectar</button>
                        : <button type="button" className="btn btn-secondary btn-sm" onClick={() => setError(null)}>Fechar</button>}
                </div>
            )}

            <div className="cc-bottom">
                {pending.length > 0 && (
                    <>
                        <PermissionPrompt key={pending[0].id} request={pending[0]} send={send} agent={agentNames[agent]} error={error} />
                        {agentPicker}
                        {versioned && <button type="button" className="btn btn-secondary btn-sm" onClick={() => send({ type: 'interrupt' })}>Interromper turno</button>}
                    </>
                )}
                <div hidden={pending.length > 0}>
                    <Composer
                        state={state}
                        send={sendMessage}
                        agentPicker={agentPicker}
                        initialText={initialText}
                        onDraftChange={onDraftChange}
                        claudeControls={claudeControls}
                        modes={modes}
                        placeholder={claudeControls ? undefined : `Peça ao ${agentNames[agent]}…`}
                        submitDisabled={submitDisabled || promptQueue.dispatching}
                        promptQueue={promptQueue}
                        livePrompt={agent === 'claude'}
                        onAttachmentError={setError}
                        onDictationError={(_code, message) => setError(message)}
                        rpc={rpc}
                        sections={sections}
                        busy={busy}
                        disabled={!state}
                        dictateUrl={dictateUrl}
                        inputRef={inputRef}
                    />
                </div>
            </div>

            {panel && (
                <div className="cc-overlay">
                    {panel.id === 'mcp' && (agent === 'codex'
                        ? <CodexMcpPanel rpc={rpc} onClose={closePanel} />
                        : <McpPanel rpc={rpc} onClose={closePanel} />)}
                    {panel.id === 'permissions' && <PermissionsPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'hooks' && <HooksPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'status' && <StatusPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'account' && <AccountPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'output' && <OutputStylePanel state={state} rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'memory' && <MemoryPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'instructions' && <InstructionsPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'sessions' && <SessionsPanel rpc={rpc} onClose={closePanel} />}
                    {panel.id === 'rewind' && <RewindPanel items={items} rpc={rpc} target={panel.target} onClose={closePanel} />}
                    {panel.id === 'export' && <ExportPanel items={items} onClose={closePanel} />}
                    {panel.id === 'commands' && (
                        <CommandsPanel
                            state={state}
                            onClose={closePanel}
                            onPick={(c) => {
                                closePanel();
                                requestAnimationFrame(() => {
                                    const el = inputRef.current;
                                    if (!el) return;
                                    // Valor controlado pelo React: usa o setter nativo + evento input.
                                    Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set.call(el, `/${c.name} `);
                                    el.dispatchEvent(new Event('input', { bubbles: true }));
                                    el.focus();
                                });
                            }}
                        />
                    )}
                    {panel.id === 'models' && (
                        <Panel title="Trocar modelo" onClose={closePanel}>
                            <div className="cc-list">
                                {(state?.models ?? []).map((m) => (
                                    <button key={m.value} type="button" className="cc-row cc-row-btn" onClick={() => call('set_model', { model: m.value === 'default' ? null : m.value }).then(closePanel)}>
                                        <span className="cc-row-main">
                                            <span>{m.displayName}</span>
                                            {m.description && <span className="cc-row-sub">{m.description}</span>}
                                        </span>
                                        {model?.value === m.value && <IconCheck size={15} />}
                                    </button>
                                ))}
                            </div>
                        </Panel>
                    )}
                    {panel.id === 'codex-account' && (
                        <Panel title="Trocar conta" onClose={closePanel}>
                            <div className="cc-list">
                                {codexAccounts.map(({ id, name }) => (
                                    <button key={id} type="button" className="cc-row cc-row-btn" disabled={locked}
                                        onClick={() => { closePanel(); if (id !== account) onCodexAccountChange(id); }}>
                                        <span>{name}</span>{id === account && <IconCheck size={15} />}
                                    </button>
                                ))}
                            </div>
                        </Panel>
                    )}
                    {panel.id === 'cockpit-account' && (
                        <CockpitAccountPanel project={project} accounts={claudeAccounts} current={claudeAccount} onClose={closePanel} onSwitched={onAccountSwitched} />
                    )}
                </div>
            )}
        </div>
    );
}

function Empty({ ready, agent }) {
    return (
        <div className="cc-empty">
            <img src="/favicon.svg" alt="" width="44" height="44" />
            <div className="cc-empty-title">{agent === 'claude' ? 'Claude Code' : agentNames[agent]}</div>
            <div className="cc-empty-sub">{ready ? 'O que vamos fazer primeiro?' : 'Iniciando…'}</div>
        </div>
    );
}

function readPref(key) {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
}

function writePref(key, value) {
    try {
        localStorage.setItem(key, value);
    } catch {
        // sem storage: só não lembra
    }
}
