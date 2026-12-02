// A regra do canal, sem Baileys: o que fazer com uma mensagem que chegou.
//
// Só conta o chat da pessoa consigo mesma ("Mensagem para mim"): mensagem
// dela (fromMe), no próprio número ou no próprio LID. `/cockpit-start`
// e `/cockpit-stop` ligam e desligam a conversa; o resto só vai pro
// assistente com ela ligada. O que o assistente mandou (prefixo ou id
// enviado) nunca volta pra ele.

export const START = "/cockpit-start";
export const STOP = "/cockpit-stop";

const IGNORE = Object.freeze({ action: "ignore" });

/** "5511...:12@s.whatsapp.net" → "5511...@s.whatsapp.net" (sem o aparelho). */
export function bareJid(jid) {
    if (typeof jid !== "string" || !jid.includes("@")) return null;
    const [user, server] = jid.split("@");
    return `${user.split(":")[0]}@${server}`;
}

/** Texto de uma mensagem (proto IMessage), ou null se não tiver. */
export function messageText(message) {
    let m = message;
    // mensagem temporária vem embrulhada
    while (m?.ephemeralMessage?.message) m = m.ephemeralMessage.message;
    const text = m?.conversation ?? m?.extendedTextMessage?.text;
    return typeof text === "string" ? text : null;
}

/**
 * @param {string} type    o `type` do messages.upsert ("notify" = nova; "append" = histórico)
 * @param {object} msg     WAMessage
 * @param {{me: ?string, lid: ?string, active: boolean, prefix: string, sentIds: Set<string>}} ctx
 * @returns {{action: "ignore"|"start"|"stop"} | {action: "forward", text: string}}
 */
export function decide(type, msg, { me, lid, active, prefix, sentIds }) {
    if (type !== "notify" || msg?.key?.fromMe !== true) return IGNORE;

    const own = [bareJid(me), bareJid(lid)].filter(Boolean);
    const chat = [bareJid(msg.key.remoteJid), bareJid(msg.key.remoteJidAlt)];
    if (!chat.some((jid) => own.includes(jid))) return IGNORE;

    if (sentIds.has(msg.key.id)) return IGNORE;

    const text = messageText(msg.message)?.trim();
    if (!text || text.startsWith(prefix)) return IGNORE;

    const command = text.toLowerCase();
    if (command === START) return { action: "start" };
    if (command === STOP) return { action: "stop" };

    return active ? { action: "forward", text } : IGNORE;
}
