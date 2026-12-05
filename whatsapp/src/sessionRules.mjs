// As decisões da sessão (session.mjs), sem Baileys, pra testar.

export const MAX_QR = 3;

/**
 * O que a lib deve ignorar, igual ao Ticketz: status, transmissão e canal.
 * O servidor manda o status dos contatos como `<status>` e segura toda a
 * fila (offline e ao vivo) até ele ser confirmado; a libzapitu-rf confirma o
 * status ignorado sem decifrar. Grupo passa e o selfChat descarta.
 */
export function ignoreJid(jid) {
    return typeof jid === "string" && (jid.endsWith("@broadcast") || jid.endsWith("@newsletter"));
}

/**
 * Versão do WhatsApp Web que a sessão anuncia, igual ao Ticketz: a publicada
 * pelo projeto Ticketz (`WA_VERSION_URL`) ou esta fixa, a maior das duas.
 * Versão velha o servidor recusa com 405, em loop. Atualizar a fixa quando a
 * publicada passar dela.
 */
export const WA_VERSION = [2, 3000, 1056109635];
export const WA_VERSION_URL = "https://waversion.ticke.tz";

const isVersion = (v) => Array.isArray(v) && v.length === 3 && v.every(Number.isInteger);

function newer(a, b) {
    for (let i = 0; i < 3; i += 1) {
        if (a[i] !== b[i]) return a[i] > b[i];
    }
    return false;
}

/** @param {() => Promise<unknown>} fetchPublished */
export async function waVersion(fetchPublished) {
    const published = await fetchPublished().catch(() => null);
    return isVersion(published) && newer(published, WA_VERSION) ? published : WA_VERSION;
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
