// A regra do canal, sem Baileys: o que fazer com uma mensagem que chegou.
//
// Só conta o chat da pessoa consigo mesma ("Mensagem para mim"): mensagem
// dela (fromMe), no próprio número ou no próprio LID. `/cockpit-start`
// e `/cockpit-stop` ligam e desligam a conversa; o resto só vai pro
// assistente com ela ligada. O que o assistente mandou (prefixo ou id
// enviado) nunca volta pra ele.

export const START = "/cockpit-start";
export const STOP = "/cockpit-stop";
export const MAX_AUDIO_SECONDS = 300;
// Mais velha que isso é histórico sincronizado, não mensagem nova. O tipo
// do upsert não serve: o WhatsApp manda mensagem nova como "append" também.
export const MAX_AGE_SECONDS = 120;

const IGNORE = Object.freeze({ action: "ignore" });

/** "5511...:12@s.whatsapp.net" → "5511...@s.whatsapp.net" (sem o aparelho). */
export function bareJid(jid) {
    if (typeof jid !== "string" || !jid.includes("@")) return null;
    const [user, server] = jid.split("@");
    return `${user.split(":")[0]}@${server}`;
}

/** A mensagem é do chat da pessoa consigo mesma (pelo número ou pelo LID). */
export function isOwnChat(key, { me, lid }) {
    const own = [bareJid(me), bareJid(lid)].filter(Boolean);
    return [bareJid(key?.remoteJid), bareJid(key?.remoteJidAlt)].some((jid) => own.includes(jid));
}

/** Mensagem temporária vem embrulhada. */
function unwrap(message) {
    let m = message;
    while (m?.ephemeralMessage?.message) m = m.ephemeralMessage.message;
    return m;
}

/** Texto de uma mensagem (proto IMessage), ou null se não tiver. */
export function messageText(message) {
    const m = unwrap(message);
    const text = m?.conversation ?? m?.extendedTextMessage?.text;
    return typeof text === "string" ? text : null;
}

/**
 * @param {string} type    o `type` do messages.upsert ("notify" ou "append"; os dois trazem mensagem nova)
 * @param {object} msg     WAMessage
 * @param {{me: ?string, lid: ?string, active: boolean, prefix: string, sentIds: Set<string>, now?: number}} ctx  now em segundos
 * @returns {{action: "ignore"|"start"|"stop"|"too_long"} | {action: "forward", text: string} | {action: "audio", msg: object}}
 */
export function decide(type, msg, { me, lid, active, prefix, sentIds, now = Date.now() / 1000 }) {
    if ((type !== "notify" && type !== "append") || msg?.key?.fromMe !== true) return IGNORE;

    // Sem data não dá pra dizer que é velha: vale.
    const sentAt = Number(msg.messageTimestamp ?? 0);
    if (sentAt && sentAt < now - MAX_AGE_SECONDS) return IGNORE;

    if (!isOwnChat(msg.key, { me, lid })) return IGNORE;

    if (sentIds.has(msg.key.id)) return IGNORE;

    const audio = unwrap(msg.message)?.audioMessage;
    if (audio) {
        if (!active) return IGNORE;
        return (audio.seconds ?? 0) > MAX_AUDIO_SECONDS ? { action: "too_long" } : { action: "audio", msg };
    }

    const text = messageText(msg.message)?.trim();
    if (!text || text.startsWith(prefix)) return IGNORE;

    const command = text.toLowerCase();
    if (command === START) return { action: "start" };
    if (command === STOP) return { action: "stop" };

    return active ? { action: "forward", text } : IGNORE;
}
