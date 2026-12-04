/**
 * Interromper o turno de uma sessão e avisar o Cockpit. O hook Stop não
 * roda numa interrupção, então sem o aviso a sessão ficava "rodando" no
 * Cockpit (o dock do assistente preso em "Pensando…").
 *
 * deps: { getChat, interruptChat, writeToSession, report } — injetadas pra
 * testar sem processo de verdade.
 */
export async function interruptSession(id, deps) {
    const ok = deps.getChat(id) ? await deps.interruptChat(id) : deps.writeToSession(id, "\x1b");
    if (ok) deps.report(id);
    return Boolean(ok);
}

/** Teclas que interrompem o turno (teclar do assistente num chat). */
export function interrupts(keys) {
    return Array.isArray(keys) && keys.some((k) => k === "esc" || k === "ctrl-c");
}
