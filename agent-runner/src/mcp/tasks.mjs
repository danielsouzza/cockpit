// Ferramentas `tarefas_abertas` e `fechar_tarefas` do MCP projects: o
// assistente lista as tarefas que mandou aos projetos e fecha as que o
// usuário mandar. Fechar só tira do Cockpit: não para o projeto.
// `api` é o cliente do Cockpit (/api/assistant/tasks).

const STATUS = {
    pending: "pendente",
    queued: "na fila (plano)",
    planning: "planejando",
    approved: "plano aprovado",
    executing: "executando",
};

/** "há 2 dias", "há 3 horas", "há 1 hora", "há 2 minutos", "agora há pouco". */
function age(createdAt, now) {
    const minutes = Math.floor((now - new Date(createdAt)) / 60_000);
    const [n, unit] = minutes >= 1440 ? [Math.floor(minutes / 1440), ["dia", "dias"]] : minutes >= 60 ? [Math.floor(minutes / 60), ["hora", "horas"]] : [minutes, ["minuto", "minutos"]];
    return n < 1 ? "agora há pouco" : `há ${n} ${n === 1 ? unit[0] : unit[1]}`;
}

const oneLine = (text) => String(text ?? "").replace(/\s+/g, " ").trim();

/** @returns {Promise<string>} uma linha por tarefa aberta (de um projeto, se vier) */
export async function listTasks(api, project = {}, now = new Date()) {
    const { tasks } = await api(project.id ? `tasks?project=${project.id}` : "tasks");

    if (!tasks.length) return project.name ? `Nenhuma tarefa aberta de ${project.name}.` : "Nenhuma tarefa aberta.";

    const lines = tasks.map((t) => `#${t.id} · ${t.project} · ${STATUS[t.status] ?? t.status} · ${age(t.created_at, now)} · "${oneLine(t.instruction)}"`);
    return [`${tasks.length} ${tasks.length === 1 ? "tarefa aberta" : "tarefas abertas"}:`, ...lines].join("\n");
}

const ids = (list) => list.map((id) => `#${id}`).join(", ");

/** @returns {Promise<string>} o que foi fechado, pra o assistente confirmar */
export async function closeTasks(api, taskIds) {
    const { closed, already, missing } = await api("tasks/close", { method: "POST", body: JSON.stringify({ ids: taskIds }) });

    const parts = [closed.length ? `Fechei ${ids(closed)}.` : "Nenhuma fechada agora."];
    if (already.length) parts.push(`Já estavam fechadas: ${ids(already)}.`);
    if (missing.length) parts.push(`Não existem: ${ids(missing)}.`);
    return parts.join(" ");
}
