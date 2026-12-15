const agentKey = (projectId) => `cockpit:chat:agent:${projectId}`;

export function projectAgent(projectId) {
    try {
        const saved = sessionStorage.getItem(agentKey(projectId));
        return ['claude', 'codex', 'opencode'].includes(saved) ? saved : 'claude';
    } catch {
        return 'claude';
    }
}

export function rememberProjectAgent(projectId, agent) {
    try { sessionStorage.setItem(agentKey(projectId), agent); }
    catch { /* The current view still keeps the selection in React state. */ }
}
