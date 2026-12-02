// Entre a sessão do WhatsApp (session.mjs) e o Cockpit (server.mjs):
// guarda se a conversa está ligada, repassa o que a pessoa escreve e
// manda as respostas do assistente pro próprio número, com o prefixo.
import { bareJid, decide } from "./selfChat.mjs";

const SENT_IDS_LIMIT = 200;

/**
 * @param {object} deps
 * @param {(events: {onState: Function, onMessages: Function}) => {send: Function, logout: Function}} deps.openSession
 * @param {{load: () => object, save: (data: object) => void}} deps.store  onde a conversa ligada sobrevive ao restart
 * @param {(text: string) => Promise<void>} deps.forward  entrega ao assistente (Laravel)
 * @param {string} deps.prefix
 */
export function createBridge({ openSession, store, forward, prefix, log = console }) {
    let session = null;
    let active = store.load()?.active === true;
    const conn = { state: "disconnected", qr: null, me: null, lid: null };
    const sentIds = new Set();

    const events = {
        onState(patch) {
            Object.assign(conn, { qr: null }, patch);
            if (conn.state !== "connected") Object.assign(conn, { me: null, lid: null });
            if (conn.state === "disconnected") session = null;
        },
        async onMessages(type, messages) {
            for (const msg of messages) {
                await handle(decide(type, msg, { me: conn.me, lid: conn.lid, active, prefix, sentIds }));
            }
        },
    };

    async function handle(decision) {
        if (decision.action === "start") return setActive(true);
        if (decision.action === "stop") return setActive(false);
        if (decision.action !== "forward") return;
        try {
            await forward(decision.text);
        } catch (e) {
            log.warn?.(`whatsapp: não entreguei ao assistente: ${e.message}`);
            await say(`não consegui falar com o assistente (${e.message}).`);
        }
    }

    /** Manda pro próprio número; false se não estiver conectado. */
    async function say(text) {
        if (!session || conn.state !== "connected" || !conn.me) return false;
        const id = await session.send(bareJid(conn.me), `${prefix} ${text}`);
        sentIds.add(id);
        if (sentIds.size > SENT_IDS_LIMIT) sentIds.delete(sentIds.values().next().value);
        return true;
    }

    async function setActive(on) {
        active = on;
        store.save({ active });
        await say(on ? "conversa iniciada. Mande /cockpit-stop para encerrar." : "conversa encerrada. Mande /cockpit-start para voltar.");
    }

    return {
        status: () => ({ state: conn.state, qr: conn.qr, number: conn.me ? bareJid(conn.me).split("@")[0] : null, active }),

        async connect() {
            if (session) return;
            conn.state = "connecting";
            session = openSession(events);
        },

        async logout() {
            const current = session;
            session = null;
            Object.assign(conn, { state: "disconnected", qr: null, me: null, lid: null });
            await current?.logout();
        },

        setActive,

        /** Resposta do assistente: só com a conversa ligada. */
        async reply(text) {
            if (!active) return { sent: false };
            return { sent: await say(text) };
        },
    };
}
