// Subagente "editor" (Configurações → Projetos): o Laravel manda a definição
// no spawn e aqui vira opções do chat (SDK) ou argumentos do terminal (CLI).
import assert from "node:assert/strict";
import { test } from "node:test";
import { chatOptions, cliArgs } from "../src/delegation.mjs";
import { claudeArgs } from "../src/ptyRegistry.mjs";

const delegation = {
    name: "editor",
    model: "sonnet",
    description: "Aplica edições já decididas.",
    prompt: "Execute exatamente o que recebeu.",
    instructions: "Use o subagente editor com o plano completo.",
};

test("sem delegação: nada muda", () => {
    assert.deepEqual(chatOptions(undefined), {});
    assert.deepEqual(chatOptions(null), {});
    assert.deepEqual(cliArgs(undefined), []);
    assert.deepEqual(cliArgs(null), []);
});

test("chat: o subagente no modelo pedido e a instrução anexada ao prompt do Claude Code", () => {
    assert.deepEqual(chatOptions(delegation), {
        agents: { editor: { description: "Aplica edições já decididas.", prompt: "Execute exatamente o que recebeu.", model: "sonnet" } },
        systemPrompt: { type: "preset", preset: "claude_code", append: "Use o subagente editor com o plano completo." },
    });
});

test("terminal: --agents com JSON válido e --append-system-prompt", () => {
    const args = cliArgs(delegation);

    assert.equal(args[0], "--agents");
    assert.deepEqual(JSON.parse(args[1]), { editor: { description: "Aplica edições já decididas.", prompt: "Execute exatamente o que recebeu.", model: "sonnet" } });
    assert.deepEqual(args.slice(2), ["--append-system-prompt", "Use o subagente editor com o plano completo."]);
});

test("sem instrução: só o subagente, o prompt do Claude Code fica como está", () => {
    const { instructions, ...bare } = delegation;

    assert.equal("systemPrompt" in chatOptions(bare), false);
    assert.deepEqual(Object.keys(chatOptions(bare)), ["agents"]);
    assert.deepEqual(cliArgs({ ...bare, instructions: "" }), ["--agents", cliArgs(delegation)[1]]);
});

test("definição sem nome ou sem modelo não vira subagente", () => {
    assert.deepEqual(chatOptions({ ...delegation, name: "" }), {});
    assert.deepEqual(chatOptions({ ...delegation, model: "" }), {});
    assert.deepEqual(cliArgs({ ...delegation, name: "" }), []);
});

test("claudeArgs soma a delegação sem perder as outras flags", () => {
    const args = claudeArgs({ initialPrompt: "oi", resumeSessionId: "s1", permissionMode: "plan", model: "opus", cockpitMcp: "/mcp.json", delegation });

    assert.equal(args[0], "oi");
    assert.ok(args.includes("--resume") && args.includes("--permission-mode") && args.includes("--model") && args.includes("--mcp-config"));
    assert.equal(args[args.indexOf("--agents") + 1], cliArgs(delegation)[1]);
    assert.ok(args.includes("--append-system-prompt"));
    // --allowedTools é variádico: nada depois dele.
    assert.equal(args.at(-1), "mcp__cockpit");
});

test("claudeArgs sem delegação é o de sempre", () => {
    const args = claudeArgs({ initialPrompt: "oi", cockpitMcp: "/mcp.json" });

    assert.equal(args.includes("--agents"), false);
    assert.equal(args.includes("--append-system-prompt"), false);
});
