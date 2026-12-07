// Todas as contas do GitHub no `claude` de cada projeto: um hosts.yml do
// `gh` por sessão (GH_CONFIG_DIR) no lugar de um GH_TOKEN só.
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";

const base = fs.mkdtempSync(path.join(os.tmpdir(), "gh-contas-"));
process.env.COCKPIT_GITHUB_TOKEN_DIR = base;
process.env.COCKPIT_TRANSCRIPT_DIR = path.join(base, "transcripts");

const { clearGhConfigs, hostsYaml, removeGhConfig, writeGhConfig } = await import("../src/githubAccounts.mjs");
const { cleanEnv } = await import("../src/ptyRegistry.mjs");

const pessoal = { login: "fulano", token: "gho_pessoal" };
const empresa = { login: "fulano-empresa", token: "gho_empresa" };

test("hostsYaml: todas as contas em users, a ativa no topo", () => {
    assert.equal(
        hostsYaml([pessoal, empresa], "fulano-empresa"),
        [
            "github.com:",
            "    users:",
            '        "fulano":',
            '            oauth_token: "gho_pessoal"',
            '        "fulano-empresa":',
            '            oauth_token: "gho_empresa"',
            "    git_protocol: https",
            '    user: "fulano-empresa"',
            '    oauth_token: "gho_empresa"',
            "",
        ].join("\n"),
    );
});

test("hostsYaml: ativa desconhecida ou ausente cai na primeira conta", () => {
    for (const active of ["outro", undefined, null]) {
        const yaml = hostsYaml([pessoal, empresa], active);
        assert.match(yaml, /^ {4}user: "fulano"$/m);
        assert.match(yaml, /^ {4}oauth_token: "gho_pessoal"$/m);
    }
});

test("hostsYaml: conta sem login ou sem token fica de fora; nenhuma conta = null", () => {
    assert.equal(hostsYaml([], "x"), null);
    assert.equal(hostsYaml([{ login: "", token: "t" }, { login: "a", token: "" }]), null);
    assert.doesNotMatch(hostsYaml([pessoal, { login: "sem-token", token: null }]), /sem-token/);
});

test("writeGhConfig: pasta só do dono, arquivo 0600, uma pasta viva por sessão", () => {
    const first = writeGhConfig("7", [pessoal, empresa], "fulano");
    assert.equal(path.dirname(first), path.join(base, "sessions"));
    assert.equal(fs.statSync(first).mode & 0o777, 0o700);
    assert.equal(fs.statSync(path.join(first, "hosts.yml")).mode & 0o777, 0o600);
    assert.equal(fs.readFileSync(path.join(first, "hosts.yml"), "utf8"), hostsYaml([pessoal, empresa], "fulano"));

    const other = writeGhConfig("70", [pessoal], "fulano");
    const second = writeGhConfig("7", [empresa], "fulano-empresa");
    assert.notEqual(second, first);
    assert.equal(fs.existsSync(first), false, "a pasta antiga da mesma sessão sai");
    assert.equal(fs.existsSync(other), true, "a de outra sessão (70) fica");

    removeGhConfig(second);
    assert.equal(fs.existsSync(second), false);
    removeGhConfig(null);

    clearGhConfigs();
    assert.equal(fs.existsSync(other), false);
});

test("writeGhConfig: sem conta válida não cria nada", () => {
    assert.equal(writeGhConfig("8", [], "x"), null);
    assert.equal(writeGhConfig("8", undefined, "x"), null);
});

test("cleanEnv: com a pasta das contas usa GH_CONFIG_DIR, sem GH_TOKEN, e o git pede ao gh", () => {
    process.env.GH_TOKEN = "do-runner";
    const env = cleanEnv(null, "gho_um_so", undefined, "/tmp/contas");
    assert.equal(env.GH_CONFIG_DIR, "/tmp/contas");
    assert.equal(env.GH_TOKEN, undefined);
    assert.equal(env.GIT_CONFIG_COUNT, "2");
    assert.equal(env.GIT_CONFIG_VALUE_1, "!gh auth git-credential");
});

test("cleanEnv: sem a pasta, o token do projeto como antes", () => {
    process.env.GH_CONFIG_DIR = "/herdado";
    const env = cleanEnv(null, "gho_um_so");
    assert.equal(env.GH_TOKEN, "gho_um_so");
    assert.equal(env.GH_CONFIG_DIR, undefined);
    assert.equal(env.GIT_CONFIG_VALUE_1, "!gh auth git-credential");
    delete process.env.GH_CONFIG_DIR;
    delete process.env.GH_TOKEN;
});

test("gh de verdade lê as duas contas, com a do projeto ativa", { skip: !hasGh() }, () => {
    const dir = writeGhConfig("9", [pessoal, empresa], "fulano-empresa");
    const env = { ...cleanEnv(null, null, undefined, dir), GH_PROMPT_DISABLED: "1" };
    const out = execFileSync("gh", ["auth", "status", "--json", "hosts"], { env, encoding: "utf8" });
    const hosts = JSON.parse(out).hosts["github.com"];
    assert.deepEqual(hosts.map((h) => h.login).sort(), ["fulano", "fulano-empresa"]);
    assert.equal(hosts.find((h) => h.active).login, "fulano-empresa");
    assert.equal(execFileSync("gh", ["auth", "token", "-u", "fulano"], { env, encoding: "utf8" }).trim(), "gho_pessoal");
    removeGhConfig(dir);
});

function hasGh() {
    try {
        execFileSync("gh", ["--version"]);
        return true;
    } catch {
        return false;
    }
}
