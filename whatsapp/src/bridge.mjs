// Entre a sessão do WhatsApp (session.mjs) e o Cockpit (server.mjs):
// guarda se a conversa está ligada, repassa o que a pessoa escreve e
// manda as respostas do assistente pro próprio número, com o prefixo.
import { phoneCandidates } from "./contacts.mjs";
import { bareJid, decide, isOwnChat } from "./selfChat.mjs";

const SENT_IDS_LIMIT = 200;
// "Ouvi" de nota de voz espera a resposta do assistente pra ir junto;
// sem resposta nesse prazo, sai sozinho.
const HEARD_FLUSH_MS = 180_000;
// Mensagem do próprio celular, no chat com o assistente, que chegou sem dar
// pra decifrar (stub CIPHERTEXT): a tela avisa enquanto houver alguma nessa
// janela. Grupo não conta: lá a falha não afeta o canal.
const CIPHERTEXT = 2;
const DECRYPT_WINDOW_MS = 10 * 60_000;
// "Digitando…" antes de cada mensagem, pra não parecer robô: proporcional
// ao texto, com um pouco de variação, entre o mínimo e o máximo.
const TYPING_MS_PER_CHAR = 25;
const TYPING_MIN_MS = 800;
const TYPING_MAX_MS = 4000;

/** Quanto tempo "digitando" antes de mandar `text`; `random` em [0, 1) dá ±15%. */
export function typingDelay(text, random = Math.random) {
    const base = Math.min(TYPING_MAX_MS, Math.max(TYPING_MIN_MS, text.length * TYPING_MS_PER_CHAR));
    return Math.round(base * (0.85 + random() * 0.3));
}

/**
 * @param {object} deps
 * @param {(events: {onState: Function, onMessages: Function}) => {send: Function, logout: Function}} deps.openSession
 * @param {{load: () => object, save: (data: object) => void}} deps.store  onde a conversa ligada sobrevive ao restart
 * @param {(text: string) => Promise<void>} deps.forward  entrega ao assistente (Laravel)
 * @param {(ogg: Buffer) => Promise<string>} deps.deliverAudio  transcreve e entrega (Laravel); devolve o texto ouvido
 * @param {string} deps.prefix
 * @param {(ms: number) => Promise<void>} [deps.delay]  espera da digitação (testes trocam)
 */
export function createBridge({
    openSession,
    store,
    forward,
    deliverAudio,
    prefix,
    delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    random = Math.random,
    contacts = null,
    now = () => Date.now(),
    log = console,
}) {
    let session = null;
    const saved = store.load() ?? {};
    let active = saved.active === true;
    // avisos dos projetos: ligados até alguém desligar
    let notices = saved.notices !== false;
    const conn = { state: "disconnected", qr: null, me: null, lid: null };
    const sentIds = new Set();
    let heard = [];
    let heardTimer = null;
    let queue = Promise.resolve();
    let decryptFailures = [];

    const events = {
        /** Contatos sincronizados pelo WhatsApp (nomes salvos no celular). */
        onContacts(list) {
            contacts?.upsert(list);
        },
        onState(patch) {
            Object.assign(conn, { qr: null }, patch);
            // Sem contatos guardados (login novo, ou antes deste recurso): pede
            // ao WhatsApp a sincronização, que traz os nomes salvos no celular.
            if (conn.state === "connected" && contacts && contacts.count() === 0) {
                Promise.resolve(session?.resyncContacts?.()).catch((e) => log.warn?.(`whatsapp: contatos não sincronizados: ${e.message}`));
            }
            if (conn.state !== "connected") Object.assign(conn, { me: null, lid: null });
            if (conn.state === "disconnected") session = null;
        },
        async onMessages(type, messages) {
            for (const msg of messages) {
                if (msg?.key?.fromMe && msg.messageStubType === CIPHERTEXT && isOwnChat(msg.key, conn)) {
                    decryptFailures.push(now());
                    log.warn?.("whatsapp: mensagem do seu celular chegou sem dar pra decifrar (sessão de criptografia com o celular).");
                }
                await handle(decide(type, msg, { me: conn.me, lid: conn.lid, active, prefix, sentIds }));
            }
        },
    };

    async function handle(decision) {
        if (decision.action === "start") return setActive(true);
        if (decision.action === "stop") return setActive(false);
        if (decision.action === "audio") return hear(decision.msg);
        if (decision.action === "too_long") return say("áudio longo demais: mande notas de até 5 min.");
        if (decision.action !== "forward") return;
        try {
            await forward(decision.text);
        } catch (e) {
            log.warn?.(`whatsapp: não entreguei ao assistente: ${e.message}`);
            await say(`não consegui falar com o assistente (${e.message}).`);
        }
    }

    /** Nota de voz: o texto que a transcrição devolveu entra no próximo "Ouvi". */
    async function hear(msg) {
        try {
            heard.push(await deliverAudio(await session.download(msg)));
        } catch (e) {
            log.warn?.(`whatsapp: nota de voz não transcrita: ${e.message}`);
            return say(`não consegui transcrever o áudio (${e.message}).`);
        }
        clearTimeout(heardTimer);
        heardTimer = setTimeout(() => say(takeHeard().trim()), HEARD_FLUSH_MS);
    }

    /** `Ouvi: "a" / "b"` + linha em branco, e esvazia; "" se não houver. */
    function takeHeard() {
        clearTimeout(heardTimer);
        if (heard.length === 0) return "";
        const line = `Ouvi: ${heard.map((t) => `"${t}"`).join(" / ")}`;
        heard = [];
        return `${line}\n\n`;
    }

    const online = () => session && conn.state === "connected" && conn.me;

    /**
     * Manda pro próprio número, na fila: uma mensagem de cada vez, cada uma
     * com o "digitando…" antes. Resolve false se não estiver conectado (ou
     * cair no meio); nunca rejeita.
     */
    function say(text) {
        return enqueue(null, `${prefix} ${text}`);
    }

    /** `to` null = o próprio número (as mensagens do assistente). */
    function enqueue(to, body) {
        const job = queue.then(() => deliver(to, body));
        queue = job;
        return job;
    }

    async function deliver(to, body) {
        if (!online()) return false;
        const current = session;
        const jid = to ?? bareJid(conn.me);
        try {
            await presence(current, jid, true);
            await delay(typingDelay(body, random));
            if (!online()) return false;
            const id = await current.send(jid, body);
            sentIds.add(id);
            if (sentIds.size > SENT_IDS_LIMIT) sentIds.delete(sentIds.values().next().value);
            await presence(current, jid, false);
            return true;
        } catch (e) {
            log.warn?.(`whatsapp: mensagem não enviada: ${e.message}`);
            return false;
        }
    }

    /** "digitando…" ligado/desligado; falhar aqui não impede o envio. */
    async function presence(current, jid, on) {
        try {
            await current.typing?.(jid, on);
        } catch (e) {
            log.warn?.(`whatsapp: presença não enviada: ${e.message}`);
        }
    }

    async function setActive(on) {
        active = on;
        store.save({ active, notices });
        // confirmação na fila; quem ligou (Cockpit ou o chat) não espera a digitação
        void say(on ? "conversa iniciada. Mande /cockpit-stop para encerrar." : "conversa encerrada. Mande /cockpit-start para voltar.");
    }

    return {
        status: () => {
            decryptFailures = decryptFailures.filter((at) => at > now() - DECRYPT_WINDOW_MS);
            return {
                state: conn.state,
                qr: conn.qr,
                number: conn.me ? bareJid(conn.me).split("@")[0] : null,
                active,
                notices,
                decryptFailures: decryptFailures.length,
            };
        },

        async connect() {
            if (session) return;
            conn.state = "connecting";
            session = openSession(events);
        },

        async logout() {
            const current = session;
            session = null;
            Object.assign(conn, { state: "disconnected", qr: null, me: null, lid: null });
            decryptFailures = [];
            await current?.logout();
        },

        setActive,

        async setNotices(on) {
            notices = on;
            store.save({ active, notices });
            void say(on ? "avisos dos projetos ligados." : "avisos dos projetos desligados. As respostas ao que você mandar daqui continuam.");
        },

        /**
         * Do assistente: `reply` (ao que veio daqui) ou `notice` (aviso de
         * projeto, que também respeita o interruptor dos avisos). Só com a
         * conversa ligada; entra na fila e volta na hora. O "Ouvi" vai só
         * junto de uma resposta.
         */
        async reply(text, kind = "reply") {
            if (!active || conn.state !== "connected") return { sent: false };
            if (kind === "notice") {
                if (!notices) return { sent: false };
                void say(text);
            } else {
                void say(takeHeard() + text);
            }
            return { sent: true };
        },

        /** Desligar: a sessão grava o que falta antes de o processo sair. */
        async close() {
            await session?.close?.();
        },

        /** Contatos salvos, pelo nome ou pedaço do número. */
        contacts: (query) => contacts?.search(query) ?? [],

        /**
         * Mensagem pra outra pessoa, quando o usuário pede ao assistente: o
         * texto como está (sem o prefixo), com "digitando…" no chat dela, na
         * mesma fila. `to`: jid de um contato ou número ditado.
         */
        async sendTo(to, text) {
            const body = String(text ?? "").trim();
            if (!online()) return { sent: false, error: "WhatsApp não conectado." };
            if (body === "") return { sent: false, error: "Texto vazio." };

            let jid = String(to ?? "").includes("@") ? String(to) : null;
            if (!jid) {
                const candidates = phoneCandidates(to);
                if (candidates.length === 0) return { sent: false, error: `Número inválido: ${to}.` };
                jid = await session.lookup(candidates);
                if (!jid) return { sent: false, error: `Esse número não está no WhatsApp: ${to}.` };
            }

            const sent = await enqueue(jid, body);
            if (!sent) return { sent: false, error: "Não consegui enviar (o WhatsApp caiu no meio?)." };
            const number = jid.split("@")[0];
            const name = (contacts?.search(number) ?? []).find((c) => c.jid === jid)?.name ?? null;
            return { sent: true, jid, number, name };
        },

        /** Quando a fila de mensagens esvaziar (testes). */
        idle: () => queue,
    };
}
