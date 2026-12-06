import { listSessions } from "@anthropic-ai/claude-agent-sdk";

/**
 * Conversas de uma pasta (as do Claude, lidas dos arquivos dele), mais
 * recentes primeiro e sem as arquivadas. Servem o menu Conversas do chat
 * e a ferramenta `chat` do assistente, que funciona com o chat fechado.
 */
export function toConversations(sessions) {
    return sessions
        .filter((s) => !s.archived)
        .map((s) => ({ id: s.sessionId, title: s.customTitle || s.summary || s.firstPrompt || s.sessionId, modified: s.lastModified, branch: s.gitBranch }))
        .sort((a, b) => (b.modified ?? 0) - (a.modified ?? 0));
}

export async function listConversations(dir, limit = 60, list = listSessions) {
    return toConversations(await list({ dir, limit }));
}
