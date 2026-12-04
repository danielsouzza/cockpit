// Pasta do transcript do Claude Code: ele troca todo caractere que não é
// letra ou número por "-", não só a barra. Com só a barra trocada, o
// assistente (~/.cockpit/assistant) e projetos com "_" (novo_mentor) não
// tinham o limite confirmado nem a conversa retomada.
import assert from "node:assert/strict";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { claudeProjectDir } from "../src/claudePaths.mjs";
import { confirmLimit } from "../src/usageLimit.mjs";

test("pasta do projeto como o Claude Code grava", () => {
    const projects = path.join(os.homedir(), ".claude", "projects");
    assert.equal(claudeProjectDir("/Users/eu/.cockpit/assistant"), path.join(projects, "-Users-eu--cockpit-assistant"));
    assert.equal(claudeProjectDir("/Users/eu/novo_mentor/mento_app_2"), path.join(projects, "-Users-eu-novo-mentor-mento-app-2"));
    assert.equal(claudeProjectDir("/home/eu/projetos/loja"), path.join(projects, "-home-eu-projetos-loja"));
});

test("limite confirmado no transcript de um caminho com ponto (o assistente)", () => {
    const home = fs.mkdtempSync(path.join(os.tmpdir(), "home-"));
    const previous = process.env.HOME;
    process.env.HOME = home;
    try {
        const dir = path.join(home, ".claude", "projects", "-Users-eu--cockpit-assistant");
        fs.mkdirSync(dir, { recursive: true });
        const entry = {
            uuid: "u1",
            isApiErrorMessage: true,
            error: "rate_limit",
            timestamp: new Date().toISOString(),
            message: { content: [{ type: "text", text: "You've hit your 5-hour limit · resets 2:40am (UTC)" }] },
        };
        fs.writeFileSync(path.join(dir, "s.jsonl"), JSON.stringify(entry) + "\n");

        assert.deepEqual(confirmLimit("/Users/eu/.cockpit/assistant", Date.now() - 60_000), {
            uuid: "u1",
            message: "You've hit your 5-hour limit · resets 2:40am (UTC)",
        });
    } finally {
        process.env.HOME = previous;
        fs.rmSync(home, { recursive: true });
    }
});
