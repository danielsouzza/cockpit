import { useEffect, useRef, useState } from 'react';
import Composer from './Composer';
import OpenCodeQuestionPrompt from './OpenCodeQuestionPrompt';
import { IconBolt, IconCode, IconPlan } from './icons';
import Timeline from './Timeline';

const modes = [
    { value: 'build', label: 'Build', desc: 'Implementa mudanças no projeto, seguindo as permissões da sessão', icon: IconCode },
    { value: 'plan', label: 'Plano', desc: 'Analisa o projeto e prepara um plano', icon: IconPlan },
    { value: 'auto', label: 'Auto', desc: 'No próximo envio, permite edições e comandos Bash sem pedir aprovação a cada ação', icon: IconBolt },
];

const modelKey = ({ providerID, modelID }) => `${providerID}/${modelID}`;

function useOpenCodePreference(directory, name, defaultValue) {
    const key = `cockpit:opencode:${name}:${directory}`;
    const [value, setValue] = useState(() => {
        try {
            return localStorage.getItem(key) ?? defaultValue;
        } catch {
            return defaultValue;
        }
    });

    return [value, (next) => {
        setValue(next);
        try {
            localStorage.setItem(key, next);
        } catch {
            // The selection still applies for this visit.
        }
    }];
}

function timelineItems(messages) {
    return messages.flatMap(({ info, parts }) => {
        if (info.role === 'user') {
            return [{
                kind: 'user',
                key: info.id,
                text: parts.filter((part) => part.type === 'text' && !part.synthetic).map((part) => part.text).join('\n'),
                files: parts.filter((part) => part.type === 'file').map((part) => part.filename ?? 'Anexo'),
            }];
        }
        const blocks = parts.flatMap((part) => {
            if (part.type === 'text') return [{ type: 'text', text: part.text }];
            if (part.type === 'reasoning') return [{ type: 'thinking', thinking: part.text }];
            if (part.type !== 'tool') return [];
            const { status, input, output, error } = part.state;
            const result = status === 'completed' || status === 'error'
                ? { is_error: status === 'error', content: output ?? error ?? '' }
                : null;
            return [{ type: 'tool', tool: { name: part.tool, input, result } }];
        });
        return [{ kind: 'assistant', key: info.id, id: info.id, blocks }];
    });
}

export default function OpenCodeView({ wsBase, hookToken, directory }) {
    const [socket, setSocket] = useState(null);
    const [snapshot, setSnapshot] = useState(null);
    const [models, setModels] = useState([]);
    const [commands, setCommands] = useState([]);
    const [model, setModel] = useOpenCodePreference(directory, 'model', '');
    const [savedMode, setMode] = useOpenCodePreference(directory, 'mode', 'build');
    const mode = modes.find(({ value }) => value === savedMode)?.value ?? 'build';
    const pendingPrompt = useRef(null);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState('');
    const [connection, setConnection] = useState(0);

    useEffect(() => {
        const params = new URLSearchParams({ token: hookToken, directory });
        const ws = new WebSocket(`${wsBase}/ws/chat/opencode?${params}`);
        ws.onopen = () => setSocket(ws);
        ws.onmessage = ({ data }) => {
            const message = JSON.parse(data);
            if (message.type === 'models') {
                setModels(message.models);
            } else if (message.type === 'commands') {
                setCommands(message.commands);
            } else if (message.type === 'snapshot') {
                setSnapshot(message);
            } else if (message.type === 'accepted') {
                pendingPrompt.current?.(true);
                pendingPrompt.current = null;
                setSnapshot((current) => current && { ...current, busy: true });
                setSending(false);
            } else if (message.type === 'error') {
                pendingPrompt.current?.(false);
                pendingPrompt.current = null;
                setError(message.message);
                setSending(false);
            }
        };
        ws.onclose = () => {
            pendingPrompt.current?.(false);
            pendingPrompt.current = null;
            setSocket(null);
            setSending(false);
            setError((current) => current || 'Conexão com o OpenCode encerrada.');
        };
        return () => {
            pendingPrompt.current?.(false);
            pendingPrompt.current = null;
            ws.onopen = ws.onmessage = ws.onclose = null;
            ws.close();
        };
    }, [wsBase, hookToken, directory, connection]);

    const ready = socket?.readyState === WebSocket.OPEN && snapshot;
    const busy = sending || snapshot?.busy;
    const selectedModel = models.find((item) => modelKey(item) === model);
    const send = (message) => {
        if (socket?.readyState !== WebSocket.OPEN) return false;
        socket.send(JSON.stringify(message));
        return true;
    };
    const sendFromComposer = (message) => {
        if (message.type !== 'prompt') return send(message);
        if (!ready || busy || pendingPrompt.current || !selectedModel) return false;
        setError('');
        setSending(true);
        return new Promise((resolve) => {
            pendingPrompt.current = resolve;
            send({ type: 'prompt', text: message.text, attachments: message.attachments, model: selectedModel, agent: mode });
        });
    };
    const setComposerOption = async (operation, args) => {
        if (operation === 'set_model' && models.some((item) => modelKey(item) === args.model)) {
            setModel(args.model);
        }
        if (operation === 'set_mode') setMode(args.mode);
    };
    const composerState = {
        model: selectedModel ? model : null,
        models: models.map((item) => ({
            value: modelKey(item),
            displayName: item.name,
            description: [item.priceLabel, item.supportsImage && 'Aceita imagens', item.supportsPdf && 'Aceita PDFs'].filter(Boolean).join(' · '),
        })),
        permissionMode: mode,
    };
    const dictateUrl = `${wsBase}/ws/dictate/opencode?${new URLSearchParams({ token: hookToken, language: 'pt' })}`;
    const sections = [
        {
            title: 'Modo',
            items: modes.filter(({ value }) => !commands.some(({ name }) => name === value)).map(({ value, label, desc }) => ({
                id: value, label: `/${value}`, hint: `${label} · ${desc}`, run: () => setMode(value),
            })),
        },
        {
            title: 'OpenCode',
            items: commands.map(({ name, description, model: commandModel }) => ({
                id: name, label: `/${name}`, insert: `/${name} `,
                hint: [description, commandModel].filter(Boolean).join(' · '),
            })),
        },
    ];
    const permission = snapshot?.permissions[0];
    const question = snapshot?.questions[0];
    const retry = snapshot?.retry;
    const retryTime = Number.isFinite(retry?.next) ? new Date(retry.next) : null;

    return (
        <div className="cc">
            <Timeline
                items={timelineItems(snapshot?.messages ?? [])}
                draft={{}}
                busy={busy && !retry && !permission && !question}
                empty={<div className="cc-empty"><div className="cc-empty-title">OpenCode</div></div>}
            />
            {retry && (
                <div className="cc-error" role="status">
                    {retry.message || 'O OpenCode está aguardando para tentar novamente.'}
                    {retryTime && ` Próxima tentativa: ${retryTime.toLocaleString('pt-BR')}.`}
                    {' '}
                    <button type="button" className="btn btn-secondary btn-sm" disabled={!ready} onClick={() => send({ type: 'interrupt' })}>
                        Cancelar tentativa
                    </button>
                </div>
            )}
            {error && (
                <div className="cc-error" role="alert">
                    {error}{' '}
                    {!socket && <button type="button" className="btn btn-secondary btn-sm" onClick={() => {
                        setSnapshot(null);
                        setError('');
                        setConnection((current) => current + 1);
                    }}>Reconectar</button>}
                </div>
            )}
            <div className="cc-bottom">
                {permission && <div className="cc-composer">
                    <div className="cc-input">Permitir {permission.permission}? {permission.patterns?.join(', ')}</div>
                    <div className="cc-footer">
                        <button type="button" className="btn btn-secondary btn-sm" onClick={() => send({ type: 'permission_answer', id: permission.id, reply: 'once' })}>Permitir uma vez</button>
                        <button type="button" className="btn btn-secondary btn-sm" onClick={() => send({ type: 'permission_answer', id: permission.id, reply: 'reject' })}>Recusar</button>
                        <span className="cc-grow" />
                        <button type="button" className="btn btn-secondary btn-sm" onClick={() => send({ type: 'interrupt' })}>Parar</button>
                    </div>
                </div>}
                {!permission && question && (
                    <OpenCodeQuestionPrompt
                        key={question.id}
                        questions={question.questions}
                        disabled={!ready}
                        error={error}
                        onAnswer={(answers) => {
                            setError('');
                            return send({ type: 'question_answer', id: question.id, answers });
                        }}
                    />
                )}
                <div hidden={Boolean(permission || question)}>
                    <Composer
                        state={composerState}
                        send={sendFromComposer}
                        rpc={setComposerOption}
                        sections={sections}
                        busy={busy && !retry}
                        disabled={!ready}
                        submitDisabled={busy || !selectedModel}
                        modes={modes}
                        claudeControls={false}
                        dictateUrl={dictateUrl}
                        onDictationError={(_code, message) => setError(message)}
                        placeholder="Peça ao OpenCode…"
                    />
                </div>
            </div>
        </div>
    );
}
