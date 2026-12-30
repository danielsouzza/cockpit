// Histórico do chat lido do .jsonl ao retomar a sessão. Cada compactação
// grava um compact_boundary com parentUuid null (o elo para trás fica em
// logicalParentUuid): seguir só o parentUuid perdia tudo antes da última
// compactação, e o chat reabria com 2 mensagens de uma conversa de milhares.
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { readTranscript } from "../src/transcriptHistory.mjs";

const user = (uuid, parentUuid, text, extra = {}) => ({ type: "user", uuid, parentUuid, message: { role: "user", content: text }, ...extra });
const assistant = (uuid, parentUuid, text) => ({ type: "assistant", uuid, parentUuid, message: { role: "assistant", content: [{ type: "text", text }] } });
const boundary = (uuid, logicalParentUuid) => ({ type: "system", subtype: "compact_boundary", uuid, parentUuid: null, logicalParentUuid });

function transcript(entries) {
    const file = path.join(fs.mkdtempSync(path.join(os.tmpdir(), "transcript-")), "s.jsonl");
    fs.writeFileSync(file, entries.map((e) => JSON.stringify(e)).join("\n") + "\n");
    return file;
}

// u1 → a1 → [compacta] → resumo → u2 → a2 → [compacta] → resumo → u3 → a3
const twoCompactions = [
    { type: "attachment", uuid: "att", parentUuid: null },
    user("u1", "att", "primeira"),
    assistant("a1", "u1", "resposta 1"),
    boundary("b1", "a1"),
    user("s1", "b1", "resumo 1", { isCompactSummary: true }),
    user("u2", "s1", "segunda"),
    assistant("a2", "u2", "resposta 2"),
    boundary("b2", "a2"),
    user("s2", "b2", "resumo 2", { isCompactSummary: true }),
    user("m3", "s2", "<command-name>/x</command-name>", { isMeta: true }),
    user("u3", "m3", "terceira"),
    assistant("a3", "u3", "resposta 3"),
];

const shape = (history) => history.map((e) => (e.type === "system" ? `|${e.subtype}|` : e.uuid));

test("atravessa as compactações e marca cada uma no lugar", () => {
    const history = readTranscript(transcript(twoCompactions));

    assert.deepEqual(shape(history), ["u1", "a1", "|compact_boundary|", "u2", "a2", "|compact_boundary|", "u3", "a3"]);
    assert.ok(history.every((e) => e.replay === true));
    assert.equal(history[0].message.content, "primeira");
});

test("o resumo da compactação e as mensagens meta não aparecem", () => {
    const uuids = readTranscript(transcript(twoCompactions)).map((e) => e.uuid);

    assert.ok(!uuids.includes("s1") && !uuids.includes("s2") && !uuids.includes("m3"));
});

test("limit fica com as mais recentes e não conta as marcas de compactação", () => {
    assert.deepEqual(shape(readTranscript(transcript(twoCompactions), { limit: 3 })), ["a2", "|compact_boundary|", "u3", "a3"]);
});

test("until (Rewind) começa na mensagem pedida e deixa o ramo abandonado de fora", () => {
    const file = transcript([
        ...twoCompactions,
        user("x1", "a2", "ramo do rewind"),
        assistant("x2", "x1", "resposta do ramo"),
    ]);

    assert.deepEqual(shape(readTranscript(file)), ["u1", "a1", "|compact_boundary|", "u2", "a2", "x1", "x2"]);
    assert.deepEqual(shape(readTranscript(file, { until: "u3" })), ["u1", "a1", "|compact_boundary|", "u2", "a2", "|compact_boundary|", "u3"]);
});

test("compactação que aponta para mensagem fora do arquivo segue pela última gravada antes dela", () => {
    const file = transcript([
        user("u1", null, "primeira"),
        assistant("a1", "u1", "resposta 1"),
        user("u2", "a1", "segunda"),
        boundary("b1", "nunca-gravada"),
        user("s1", "b1", "resumo", { isCompactSummary: true }),
        user("u3", "s1", "terceira"),
    ]);

    assert.deepEqual(shape(readTranscript(file)), ["u1", "a1", "u2", "|compact_boundary|", "u3"]);
});

test("arquivo que não existe dá histórico vazio", () => {
    assert.deepEqual(readTranscript(path.join(os.tmpdir(), "nao-existe", "s.jsonl")), []);
});

test("linha quebrada no meio do arquivo é pulada", () => {
    const file = transcript(twoCompactions);
    fs.appendFileSync(file, "{nao e json\n");

    assert.equal(readTranscript(file).length, 8);
});
