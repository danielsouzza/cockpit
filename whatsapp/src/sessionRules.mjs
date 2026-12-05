// As decisões da sessão (session.mjs), sem Baileys, pra testar.

export const MAX_QR = 3;

/**
 * O que o Baileys deve ignorar. Só canal (newsletter): o Baileys responde
 * jid ignorado com NACK, e NACK de status (`status@broadcast`) faz o
 * servidor derrubar a conexão e reentregar o mesmo status na volta, numa
 * queda a cada ~50 min. Status e grupo passam e o selfChat descarta.
 */
export function ignoreJid(jid) {
    return typeof jid === "string" && jid.endsWith("@newsletter");
}

/** Conexão caiu: 401 (deslogado pelo celular) e 403 apagam o login; o resto reconecta. */
export function afterClose(code) {
    return code === 401 || code === 403 ? "forget" : "reconnect";
}

/**
 * QR número `count` deste pedido de conexão. Passou do limite: apaga só se
 * nunca houve login aqui; um login existente nunca é apagado por QR não
 * lido (para e espera outro pedido).
 */
export function afterQr(count, { hadLogin }) {
    if (count <= MAX_QR) return "show";
    return hadLogin ? "stop" : "forget";
}

/** Map com limite: passou, sai o mais antigo. */
function bounded(limit) {
    const map = new Map();
    return {
        get: (key) => map.get(key),
        set(key, value) {
            map.set(key, value);
            if (map.size > limit) map.delete(map.keys().next().value);
        },
        del: (key) => map.delete(key),
        clear: () => map.clear(),
    };
}

/**
 * O que foi enviado, pelo id: o celular pede reenvio quando não decifrou, e
 * o `getMessage` do Baileys acha aqui. Fica fora do socket, então vale
 * também depois de uma reconexão.
 */
export function createSentMessages(limit = 200) {
    const store = bounded(limit);
    return {
        add(sent) {
            if (sent?.key?.id) store.set(sent.key.id, sent.message);
        },
        get: (key) => store.get(key?.id),
    };
}

/** Contador de reenvios no formato de cache que o Baileys aceita (`msgRetryCounterCache`), entre conexões. */
export function createRetryCounter(limit = 1000) {
    const store = bounded(limit);
    return {
        get: (key) => store.get(key),
        set: (key, value) => store.set(key, value),
        del: (key) => store.del(key),
        flushAll: () => store.clear(),
    };
}
