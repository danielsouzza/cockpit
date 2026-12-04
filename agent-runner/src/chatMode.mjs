// Modo da sessão em chat (padrão, editar, plano, auto). No terminal, o
// rodapé do `claude` mostrava o modo; no chat não há rodapé. O modo em
// vigor fica no state (a tela do navegador e a do assistente mostram),
// no spawnArgs (rewind/resume voltam nele) e vai pro Cockpit (onMode), que
// guarda pra reabrir no mesmo modo. Funções puras sobre a `entry` do
// chatRegistry, pra dar teste sem o SDK.

/** Os modos que se trocam no chat, na ordem do shift-tab. */
export const CHAT_MODES = ["default", "acceptEdits", "plan", "auto"];

const LABELS = {
    default: "padrão (pergunta antes de editar)",
    acceptEdits: "editar arquivos sem perguntar",
    plan: "plano",
    auto: "auto",
};

export const modeLabel = (mode) => LABELS[mode] ?? mode;

export const modeLine = (mode) => `Modo: ${modeLabel(mode)}`;

export const nextMode = (mode) => CHAT_MODES[(CHAT_MODES.indexOf(mode) + 1) % CHAT_MODES.length];

/**
 * O modo em vigor mudou (troca pedida, ou o próprio CLI: ao sair do plano,
 * no init). Avisa o Cockpit só quando muda de fato.
 */
export function recordMode(entry, mode, patchState) {
    if (!mode) return entry.state.permissionMode;
    entry.spawnArgs.permissionMode = mode;
    if (entry.state.permissionMode !== mode) {
        patchState(entry, { permissionMode: mode });
        entry.spawnArgs.onMode?.(entry.key, mode);
    }
    return mode;
}

/**
 * Troca pedida (assistente, menu do chat, shift-tab). O CLI responde com o
 * modo que ficou valendo, que pode não ser o pedido: vale o dele.
 */
export async function changeMode(entry, mode, patchState) {
    if (!CHAT_MODES.includes(mode)) {
        throw Object.assign(new Error(`Modo inválido: ${mode}. Modos: ${CHAT_MODES.join(", ")}.`), { status: 422 });
    }
    const answer = await entry.query.setPermissionMode(mode);
    return recordMode(entry, answer?.mode ?? mode, patchState);
}

/**
 * Plano aprovado na tela do chat (entry.planToAuto = id do ExitPlanMode):
 * quando o resultado dessa ferramenta chega, a sessão vai pro auto — como o
 * plano aprovado no modal do Cockpit. true = trocou.
 */
export async function planApprovedToAuto(entry, msg, patchState) {
    if (!entry.planToAuto || msg?.type !== "user" || !Array.isArray(msg.message?.content)) return false;
    if (!msg.message.content.some((b) => b?.type === "tool_result" && b.tool_use_id === entry.planToAuto)) return false;

    entry.planToAuto = null;
    await changeMode(entry, "auto", patchState);
    return true;
}

/**
 * Reabertura pedida de fora (/spawn com restart: plano/auto das tarefas do
 * assistente, trocar conta): o processo velho não manda "exit" e os
 * navegadores passam pro novo.
 */
export function handOverClients(entry) {
    if (!entry) return undefined;
    entry.restarting = true;
    return entry.clients;
}
