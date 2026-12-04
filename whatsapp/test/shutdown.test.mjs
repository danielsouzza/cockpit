// Desligar com calma: o Docker manda SIGTERM a cada reconstrução. Sem
// fechar a sessão e esperar as gravações, a sessão de criptografia gravada
// fica atrás da do celular ("Bad MAC" ao subir de novo).
import assert from "node:assert/strict";
import { test } from "node:test";
import { createShutdown } from "../src/shutdown.mjs";

test("fecha na ordem, espera cada passo terminar e só então sai", async () => {
    const log = [];
    const shutdown = createShutdown({
        steps: [
            ["http", async () => log.push("http")],
            ["sessão", async () => { await new Promise((r) => setTimeout(r, 20)); log.push("sessão gravada"); }],
        ],
        exit: (code) => log.push(`exit ${code}`),
        log: { warn: () => {} },
    });

    await shutdown();

    assert.deepEqual(log, ["http", "sessão gravada", "exit 0"]);
});

test("um passo que falha não impede os outros nem a saída", async () => {
    const log = [];
    const shutdown = createShutdown({
        steps: [
            ["http", async () => { throw new Error("já fechado"); }],
            ["sessão", async () => log.push("sessão")],
        ],
        exit: (code) => log.push(`exit ${code}`),
        log: { warn: (m) => log.push(`warn ${m}`) },
    });

    await shutdown();

    assert.deepEqual(log, ["warn whatsapp: ao desligar (http): já fechado", "sessão", "exit 0"]);
});

test("SIGTERM duas vezes: desliga uma vez só", async () => {
    let exits = 0;
    let closes = 0;
    const shutdown = createShutdown({ steps: [["sessão", async () => closes++]], exit: () => exits++, log: { warn: () => {} } });

    await Promise.all([shutdown(), shutdown()]);

    assert.equal(closes, 1);
    assert.equal(exits, 1);
});
