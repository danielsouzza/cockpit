import { useCallback, useMemo, useRef, useState } from 'react';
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
import { useChatSession } from './useChatSession';

/**
 * Sessão do `claude` em modo chat — mesmas funções da extensão oficial
 * do VS Code (menu /, modos, esforço, permissões, rewind, MCP…), com a
 * cara do Cockpit. Conta: a do Cockpit (projects.claude-account).
 */
export default function ChatView({ wsUrl, dictateUrl, onNotRunning, onExit, onReady, onDisconnected, project, claudeAccounts, claudeAccount, onAccountSwitched, header }) {
    const { history, state, pending, draft, error, setError, send, rpc } = useChatSession(wsUrl, { onExit, onNotRunning, onReady, onDisconnected });
    const [panel, setPanel] = useState(null); // { id, ...props }
    const [focus, setFocus] = useState(() => readPref('cc-focus') === '1');
    const inputRef = useRef(null);

    const items = useMemo(() => buildTimeline(history), [history]);
    const busy = Boolean(state?.busy);
    const call = useCallback((op, args) => rpc(op, args).catch((e) => setError(e.message)), [rpc, setError]);

    const toggleFocus = (on) => {
        setFocus(on);
        writePref('cc-focus', on ? '1' : '0');
    };

    const prompt = (text) => send({ type: 'prompt', text, attachments: [] });
    const open = (id, props = {}) => setPanel({ id, ...props });
    const composerEvent = (name) => inputRef.current?.dispatchEvent(new Event(name));

    const model = currentModel(state);

    const sections = useMemo(() => {
        const cmds = (state?.commands ?? []).map((c) => ({
            id: `cmd-${c.name}`,
            label: `/${c.name}`,
            hint: c.description,
            search: c.name.toLowerCase(),
            insert: `/${c.name} `,
        }));

        return [
            {
                title: 'Contexto',
                items: [
                    { id: 'attach-file', label: 'Anexar arquivo', run: () => composerEvent('cc:attach') },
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
    }, [state, model, focus, claudeAccounts, claudeAccount, call]);

    const closePanel = () => {
        setPanel(null);
        requestAnimationFrame(() => inputRef.current?.focus());
    };

    return (
        <div className="cc">
            {header}

            <Timeline items={items} draft={draft} busy={busy} focus={focus} onRewind={(item) => open('rewind', { target: item })} empty={<Empty ready={state?.ready} />} />

            {error && (
                <button type="button" className="cc-error" onClick={() => setError(null)}>
                    {error}
                </button>
            )}

            <div className="cc-bottom">
                {pending.length > 0 ? (
                    <PermissionPrompt key={pending[0].id} request={pending[0]} send={send} />
                ) : (
                    <Composer
                        state={state}
                        send={send}
                        rpc={rpc}
                        sections={sections}
                        busy={busy}
                        disabled={!state}
                        dictateUrl={dictateUrl}
                        inputRef={inputRef}
                    />
                )}
            </div>

            {panel && (
                <div className="cc-overlay">
                    {panel.id === 'mcp' && <McpPanel rpc={rpc} onClose={closePanel} />}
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
                    {panel.id === 'cockpit-account' && (
                        <CockpitAccountPanel project={project} accounts={claudeAccounts} current={claudeAccount} onClose={closePanel} onSwitched={onAccountSwitched} />
                    )}
                </div>
            )}
        </div>
    );
}

function Empty({ ready }) {
    return (
        <div className="cc-empty">
            <img src="/favicon.svg" alt="" width="44" height="44" />
            <div className="cc-empty-title">Claude Code</div>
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
