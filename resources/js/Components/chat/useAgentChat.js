import { useState } from 'react';
import { useChatSession } from './useChatSession';
import { IconBolt, IconCode, IconPlan } from './icons';

const modeOptions = {
    default: { value: 'default', label: 'Padrão', desc: 'Executa o pedido seguindo as permissões da sessão', icon: IconCode },
    build: { value: 'build', label: 'Build', desc: 'Implementa mudanças seguindo as permissões da sessão', icon: IconCode },
    plan: { value: 'plan', label: 'Plano', desc: 'Analisa o projeto e prepara um plano', icon: IconPlan },
    auto: { value: 'auto', label: 'Auto', desc: 'Permite edições e comandos Bash no próximo envio', icon: IconBolt },
};

function usePreference(prefix, option, fallback) {
    const key = prefix(option);
    const [value, setValue] = useState(() => {
        try { return localStorage.getItem(key) ?? fallback; }
        catch { return fallback; }
    });
    return [value, (next) => {
        setValue(next);
        try { localStorage.setItem(key, next); } catch { /* Applies to this visit. */ }
    }];
}

export function useAgentChat(wsUrl, agent, project, account, callbacks, modelPreference, onModelChange) {
    const session = useChatSession(wsUrl, callbacks);
    const prefix = (option) => agent === 'opencode'
        ? `cockpit:opencode:${option}:${project?.path}`
        : `cockpit:${agent}:${option}:${project?.path}:${account ?? ''}`;
    const [savedModel, setModel] = usePreference(prefix, 'model', '');
    const [savedMode, setMode] = usePreference(prefix, 'mode', 'build');
    const [savedEffort, setEffort] = usePreference(prefix, 'effort', '');
    if (agent === 'claude') return onModelChange ? {
        ...session,
        rpc: (operation, args) => operation === 'set_model' ? onModelChange(args.model) : session.rpc(operation, args),
    } : session;

    const modes = (session.state?.capabilities?.modes ?? []).map((mode) => {
        if (agent === 'codex' && mode === 'autoFull') {
            return { value: mode, icon: IconBolt, label: 'Auto (acesso total)', desc: 'Sem confirmações ou isolamento do Codex. Pode acessar a rede, outros projetos, Docker e chaves SSH do runner.' };
        }
        return modeOptions[mode];
    }).filter(Boolean);
    const mode = modes.find(({ value }) => value === savedMode)?.value ?? modes[0]?.value;
    const catalog = session.state?.models ?? [];
    const preferredModel = catalog.find(({ value }) => value === (onModelChange ? modelPreference : savedModel));
    const defaultModel = catalog.find(({ isDefault }) => isDefault);
    const model = preferredModel ?? (onModelChange
        ? defaultModel ?? catalog.find(({ description }) => description === 'Gratuito')
        : catalog.find(({ value }) => value === session.state?.model) ?? defaultModel);
    const effort = model?.supportedEffortLevels?.includes(savedEffort) ? savedEffort : undefined;
    const state = session.state && { ...session.state, model: model?.value, permissionMode: mode, effort };
    const rpc = async (operation, args) => {
        if (agent === 'codex' && operation === 'mcp_status') return session.rpc(operation);
        if (operation === 'set_model' && catalog.some(({ value }) => value === args.model)) {
            if (onModelChange) await onModelChange(args.model);
            else setModel(args.model);
        }
        if (operation === 'set_mode' && modes.some(({ value }) => value === args.mode)) setMode(args.mode);
        if (operation === 'set_effort' && (args.level === null || model?.supportedEffortLevels?.includes(args.level))) setEffort(args.level ?? '');
    };
    const send = (message) => {
        if (message.type === 'permission_answer' && agent === 'opencode') {
            return session.send({ ...message, reply: message.behavior === 'allow' ? 'once' : 'reject' });
        }
        if (message.type !== 'prompt') return session.send(message);
        if (!model) return false;
        const modelArg = agent === 'opencode' ? { providerID: model.providerID, modelID: model.modelID } : model.value;
        const deliver = state?.busy || message.queued || session.promptQueue.count ? session.enqueue : session.submit;
        return deliver({ ...message, model: modelArg, agent: mode, effort });
    };
    return { ...session, state, rpc, send, modes, submitDisabled: !model };
}
