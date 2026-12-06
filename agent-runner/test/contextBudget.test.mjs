// Tamanho da conversa: o Cockpit diz no spawn quando o próprio Claude Code
// deve compactar (janela, %, compactação no sono). Cada turno relê a
// conversa inteira, então isso segura o gasto de tokens.
import assert from "node:assert/strict";
import { test } from "node:test";
import { contextEnv, limitOnce } from "../src/contextBudget.mjs";

test("assistente: janela, % e compactação no sono", () => {
    assert.deepEqual(contextEnv({ window: 100000, pct: 60, sleep: true, min_tokens: 30000 }), {
        CLAUDE_CODE_AUTO_COMPACT_WINDOW: "100000",
        CLAUDE_AUTOCOMPACT_PCT_OVERRIDE: "60",
        CLAUDE_CODE_SLEEP_COMPACT: "1",
        CLAUDE_CODE_IDLE_COMPACT_MIN_TOKENS: "30000",
    });
});

test("assistente: ferramentas carregadas na abertura (sem ToolSearch)", () => {
    assert.equal(contextEnv({ tool_search: false }).ENABLE_TOOL_SEARCH, "false");
    assert.equal("ENABLE_TOOL_SEARCH" in contextEnv({ tool_search: true }), false);
    assert.equal("ENABLE_TOOL_SEARCH" in contextEnv({ window: 200000 }), false);
});

test("compactação desabilitada preserva a configuração das ferramentas", () => {
    assert.deepEqual(contextEnv({ enabled: false, window: 100000, pct: 60, sleep: true, min_tokens: 30000, tool_search: false }), {
        DISABLE_AUTO_COMPACT: "1",
        ENABLE_TOOL_SEARCH: "false",
    });
});

test("projeto: sem % (o padrão do Claude Code)", () => {
    assert.deepEqual(contextEnv({ window: 200000, pct: null, sleep: true, min_tokens: 60000 }), {
        CLAUDE_CODE_AUTO_COMPACT_WINDOW: "200000",
        CLAUDE_CODE_SLEEP_COMPACT: "1",
        CLAUDE_CODE_IDLE_COMPACT_MIN_TOKENS: "60000",
    });
});

test("janela abaixo do mínimo do Claude Code (100 mil) sobe pro mínimo; sem nada, nada muda", () => {
    assert.equal(contextEnv({ window: 50000 }).CLAUDE_CODE_AUTO_COMPACT_WINDOW, "100000");
    assert.deepEqual(contextEnv(undefined), {});
    assert.deepEqual(contextEnv({ sleep: false, pct: 0 }), {});
    assert.deepEqual(contextEnv({ pct: 150 }), {});
});

test("o mesmo aviso de limite, uma vez por minuto por sessão", () => {
    const once = limitOnce(60_000);

    assert.equal(once("5", "limite A", 0), true);
    assert.equal(once("5", "limite A", 1_000), false);
    assert.equal(once("6", "limite A", 1_000), true);
    assert.equal(once("5", "limite B", 2_000), true);
    assert.equal(once("5", "limite A", 61_000), true);
});
