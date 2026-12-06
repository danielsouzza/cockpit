// Conversas de uma pasta: as do Claude, mais recentes primeiro, sem as
// arquivadas, com o melhor título que houver.
import assert from "node:assert/strict";
import { test } from "node:test";
import { listConversations, toConversations } from "../src/conversations.mjs";

test("título: o dado pelo usuário, o resumo, o primeiro prompt ou o id", () => {
    const list = toConversations([
        { sessionId: "a", customTitle: "Meu", summary: "Resumo", firstPrompt: "oi", lastModified: 4 },
        { sessionId: "b", summary: "Resumo", firstPrompt: "oi", lastModified: 3 },
        { sessionId: "c", firstPrompt: "oi", lastModified: 2 },
        { sessionId: "d", lastModified: 1, gitBranch: "main" },
    ]);
    assert.deepEqual(list.map((c) => c.title), ["Meu", "Resumo", "oi", "d"]);
    assert.deepEqual(list[3], { id: "d", title: "d", modified: 1, branch: "main" });
});

test("sem as arquivadas, mais recentes primeiro", () => {
    const list = toConversations([
        { sessionId: "velha", lastModified: 1 },
        { sessionId: "arquivada", lastModified: 9, archived: true },
        { sessionId: "nova", lastModified: 5 },
    ]);
    assert.deepEqual(list.map((c) => c.id), ["nova", "velha"]);
});

test("lê a pasta pedida, com o limite", async () => {
    const calls = [];
    const list = await listConversations("/p/loja", 20, async (args) => (calls.push(args), [{ sessionId: "x", lastModified: 1 }]));
    assert.deepEqual(calls, [{ dir: "/p/loja", limit: 20 }]);
    assert.equal(list[0].id, "x");
});
