// A sessão de verdade do WhatsApp (libzapitu-rf, fork do Baileys usado pelo
// Ticketz; não oficial). Fina de
// propósito: a regra fica no selfChat.mjs/bridge.mjs, testada; aqui é só
// abrir, reconectar e avisar o bridge.
//
// - Login salvo em `authDir` (equivale ao login do WhatsApp: não compartilhar),
//   com gravação atômica (authState.mjs).
// - Até MAX_QR QRs por pedido de conexão; depois para e espera outro pedido
//   (apaga só se nunca houve login aqui).
// - Deslogado pelo celular (401/403): apaga o login e para.
// - Qualquer outra queda (inclusive o 515 logo depois de ler o QR): reconecta,
//   com o socket anterior desmontado e as gravações dele terminadas.
// As decisões ficam no sessionRules.mjs, testadas.
import fs from "node:fs";
// A lib é CommonJS: tudo vem do objeto padrão.
import wa from "libzapitu-rf";
import { useAtomicAuthState } from "./authState.mjs";
import { afterClose, afterQr, createRetryCounter, createSentMessages, ignoreJid, WA_VERSION_URL, waVersion } from "./sessionRules.mjs";

const { makeWASocket, Browsers, downloadMediaMessage } = wa;
const MAX_BACKOFF_MS = 30_000;

export function sessionFactory({ authDir, logger, log = console }) {
    const wipe = () => fs.rmSync(authDir, { recursive: true, force: true });

    return function openSession(events) {
        let sock = null;
        let keys = null;
        let saveCredsNow = null;
        // Gravações da sessão em andamento: o desligamento espera todas.
        const pending = new Set();
        const track = (promise) => {
            pending.add(promise);
            promise.finally(() => pending.delete(promise)).catch(() => {});
            return promise;
        };
        let closed = false;
        let qrCount = 0;
        let retries = 0;
        let hadLogin = false;
        // Entre conexões: o que foi enviado (pro celular pedir reenvio) e o contador de reenvios.
        const sent = createSentMessages();
        const retryCounter = createRetryCounter();

        const finish = ({ forget }) => {
            closed = true;
            try {
                sock?.end(undefined);
            } catch {}
            if (forget) wipe();
            events.onState({ state: "disconnected" });
        };

        const fail = (e) => {
            log.error?.(`whatsapp: a sessão caiu sem volta: ${e?.message ?? e}`);
            finish({ forget: false });
        };

        async function start() {
            const { state, saveCreds, hadLogin: saved } = await useAtomicAuthState(authDir, { log });
            hadLogin ||= saved;
            const setKeys = state.keys.set.bind(state.keys);
            state.keys.set = (data) => track(setKeys(data));
            keys = state.keys;
            saveCredsNow = () => track(saveCreds());
            const version = await waVersion(async () => (await fetch(WA_VERSION_URL, { signal: AbortSignal.timeout(10_000) })).json());
            if (closed) return;

            sock = makeWASocket({
                auth: state,
                version,
                logger,
                browser: Browsers.ubuntu("Cockpit"),
                markOnlineOnConnect: false,
                syncFullHistory: false,
                shouldIgnoreJid: ignoreJid,
                getMessage: async (key) => sent.get(key),
                msgRetryCounterCache: retryCounter,
            });

            sock.ev.on("creds.update", () => saveCredsNow());

            sock.ev.on("connection.update", ({ connection, lastDisconnect, qr }) => {
                if (closed) return;

                if (qr) {
                    qrCount += 1;
                    const next = afterQr(qrCount, { hadLogin });
                    if (next === "forget") return finish({ forget: true });
                    if (next === "stop") {
                        log.warn?.("whatsapp: o login salvo pediu QR e ninguém leu; parei sem apagar o login.");
                        return finish({ forget: false });
                    }
                    events.onState({ state: "qr", qr });
                }

                if (connection === "open") {
                    qrCount = 0;
                    retries = 0;
                    events.onState({ state: "connected", me: sock.user?.id ?? null, lid: sock.user?.lid ?? null });
                }

                if (connection === "close") {
                    const code = lastDisconnect?.error?.output?.statusCode;
                    const reason = lastDisconnect?.error?.message ?? "sem motivo";
                    if (afterClose(code) === "forget") {
                        log.warn?.(`whatsapp: desconectado pelo celular (${code}: ${reason}); login apagado.`);
                        return finish({ forget: true });
                    }

                    retries += 1;
                    const wait = Math.min(MAX_BACKOFF_MS, 2000 * retries);
                    log.warn?.(`whatsapp: conexão caiu (${code ?? "sem código"}: ${reason}); reconectando em ${wait / 1000}s.`);
                    events.onState({ state: "connecting" });
                    const old = sock;
                    setTimeout(() => !closed && reconnect(old).catch(fail), wait);
                }
            });

            // Contatos: nomes salvos no celular (sincronização do app) e o
            // histórico da primeira conexão.
            sock.ev.on("contacts.upsert", (list) => events.onContacts?.(list));
            sock.ev.on("contacts.update", (list) => events.onContacts?.(list));
            sock.ev.on("messaging-history.set", ({ contacts }) => contacts?.length && events.onContacts?.(contacts));

            sock.ev.on("messages.upsert", ({ type, messages }) => {
                events.onMessages(type, messages).catch((e) => log.warn?.(`whatsapp: mensagem não tratada: ${e.message}`));
            });
        }

        /**
         * Como o Ticketz: desmonta o socket que caiu (listeners e conexão) e
         * espera as gravações de chave dele antes de reler o login, pra o
         * novo não abrir com sessão de criptografia atrasada.
         */
        async function reconnect(old) {
            try {
                old?.ev.removeAllListeners();
                old?.end(undefined);
            } catch {}
            await Promise.allSettled([...pending]);
            if (!closed) await start();
        }

        start().catch(fail);

        return {
            async send(jid, text) {
                if (!sock) throw new Error("WhatsApp não conectado.");
                const message = await sock.sendMessage(jid, { text });
                sent.add(message);
                return message?.key?.id ?? null;
            },
            /** Primeira forma do número que existe no WhatsApp, na ordem dada; o jid dele ou null. */
            async lookup(numbers) {
                if (!sock) throw new Error("WhatsApp não conectado.");
                for (const number of numbers) {
                    const [hit] = (await sock.onWhatsApp(number)) ?? [];
                    if (hit?.exists) return hit.jid;
                }
                return null;
            },
            /**
             * Pede o retrato completo da sincronização do app, que traz todos os
             * contatos com os nomes salvos. Sem zerar a versão guardada, o
             * WhatsApp manda só as mudanças desde a última vez (nenhum contato).
             */
            async resyncContacts() {
                if (!sock || !keys) return;
                const collections = ["critical_block", "critical_unblock_low", "regular_high", "regular_low", "regular"];
                await keys.set({ "app-state-sync-version": Object.fromEntries(collections.map((name) => [name, null])) });
                await sock.resyncAppState(collections, true);
            },
            /** "digitando…" no chat (composing) ou parado (paused). */
            async typing(jid, on) {
                await sock?.sendPresenceUpdate(on ? "composing" : "paused", jid);
            },
            /** Mídia da mensagem (nota de voz: OGG/Opus), já decifrada. */
            async download(msg) {
                if (!sock) throw new Error("WhatsApp não conectado.");
                return downloadMediaMessage(msg, "buffer", {}, { logger, reuploadRequest: sock.updateMediaMessage });
            },
            /** Desligar: para de receber, espera as gravações e grava o login uma última vez. */
            async close() {
                closed = true;
                try {
                    sock?.end(undefined);
                } catch {}
                await Promise.allSettled([...pending]);
                await saveCredsNow?.();
            },
            async logout() {
                closed = true;
                try {
                    await sock?.logout();
                } catch {}
                wipe();
            },
        };
    };
}
