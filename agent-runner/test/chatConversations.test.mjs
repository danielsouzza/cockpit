// Ferramenta `chat` (conversas): uma linha por conversa, curta.
import assert from "node:assert/strict";
import { test } from "node:test";
import { describeConversations } from "../src/mcp/conversations.mjs";

const now = 1_700_000_000_000;

test("uma por linha: atual marcada, começo do id, título e idade", () => {
    const text = describeConversations(
        [
            { id: "aaaaaaaa-1111-4111-8111-111111111111", title: "Login", modified: now - 5 * 60_000, current: true },
            { id: "bbbbbbbb-2222-4222-8222-222222222222", title: "Pix", modified: now - 3 * 3_600_000, current: false },
            { id: "cccccccc-3333-4333-8333-333333333333", title: "Boleto", modified: now - 2 * 86_400_000, current: false },
            { id: "dddddddd-4444-4444-8444-444444444444", title: "Sem data", modified: null, current: false },
        ],
        now,
    );
    assert.equal(text, ["* aaaaaaaa · Login · 5min", "- bbbbbbbb · Pix · 3h", "- cccccccc · Boleto · 2d", "- dddddddd · Sem data · ?"].join("\n"));
});

test("pasta sem conversa", () => {
    assert.equal(describeConversations([], now), "Nenhuma conversa nesta pasta.");
});
