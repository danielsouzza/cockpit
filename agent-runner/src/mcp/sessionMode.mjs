// Ferramenta `modo` do MCP projects: o assistente lê e troca o modo da
// sessão de um projeto (padrão, editar, plano, auto). No chat não há o
// rodapé do terminal pra conferir; o Cockpit (api) diz o modo em vigor.

/** Nome que o assistente usa → modo do Claude Code. */
export const MODE_NAMES = { padrao: "default", editar: "acceptEdits", plano: "plan", auto: "auto" };

const LABELS = {
    default: "padrão (pergunta antes de editar)",
    acceptEdits: "editar arquivos sem perguntar",
    plan: "plano",
    auto: "auto",
};

const label = (mode) => LABELS[mode] ?? mode;

/** @returns {Promise<string>} o que ficou valendo, pra o assistente confirmar */
export async function sessionMode(api, project, { modo, forcar } = {}) {
    if (!modo) {
        const { mode, live } = await api(`projects/${project.id}/mode`);
        return live ? `${project.name} está no modo ${label(mode)}.` : `${project.name} está fechado; abre no modo ${label(mode)}.`;
    }

    const wanted = MODE_NAMES[modo] ?? modo;
    const result = await api(`projects/${project.id}/mode`, { method: "POST", body: JSON.stringify({ mode: wanted, force: forcar ?? false }) });

    if (result.mode !== wanted) return `Pedi o modo ${label(wanted)}, mas ${project.name} ficou no modo ${label(result.mode)}.`;
    return `Pronto: ${project.name} agora está no modo ${label(result.mode)}${result.restarted ? " (o terminal foi reaberto, continuando a conversa)" : ""}.`;
}
