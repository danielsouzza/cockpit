// Login vencido: o Claude Code apaga os tokens e grava loginEnded no
// .credentials.json, mas o arquivo continua com conteúdo. O Cockpit olhava
// só o tamanho do arquivo e mostrava a conta como logada. No chat, o erro
// "Failed to authenticate" não dizia de qual conta era.
import assert from "node:assert/strict";
import { test } from "node:test";
import { credentialsLoggedIn } from "../src/accounts.mjs";
import { explainAuthFailure, explainAuthText } from "../src/authNotice.mjs";

const creds = (oauth) => JSON.stringify({ claudeAiOauth: oauth });
const FAILED = "Failed to authenticate: this login reached its time limit and cannot be renewed. Run `claude auth login` to sign in again";

test("login vencido (loginEnded, sem token) não conta como logado", () => {
    assert.deepEqual(credentialsLoggedIn(creds({ expiresAt: null, scopes: [], loginEnded: "time_limit" })), { loggedIn: false, ended: "time_limit" });
    assert.deepEqual(credentialsLoggedIn(creds({ expiresAt: null, scopes: [] })), { loggedIn: false, ended: null });
});

test("com token de acesso ou de renovação, está logado", () => {
    assert.deepEqual(credentialsLoggedIn(creds({ accessToken: "a", expiresAt: 1 })), { loggedIn: true, ended: null });
    assert.deepEqual(credentialsLoggedIn(creds({ refreshToken: "r" })), { loggedIn: true, ended: null });
});

test("arquivo vazio não está logado; formato desconhecido com conteúdo segue logado, como antes", () => {
    assert.equal(credentialsLoggedIn("").loggedIn, false);
    assert.equal(credentialsLoggedIn("   \n").loggedIn, false);
    assert.equal(credentialsLoggedIn("{nao e json").loggedIn, true);
    assert.equal(credentialsLoggedIn(JSON.stringify({ outra: 1 })).loggedIn, true);
});

test("erro de autenticação no resultado ganha o nome e o e-mail da conta", () => {
    const msg = { type: "result", is_error: true, result: FAILED, uuid: "r1" };
    const out = explainAuthFailure(msg, { name: "aguia", email: "eu@aguia.com" });

    assert.match(out.result, /^A conta "aguia" \(eu@aguia\.com\) saiu do login/);
    assert.match(out.result, /Configurações › Contas do Claude/);
    assert.ok(out.result.endsWith(FAILED));
    assert.equal(msg.result, FAILED, "não muda a mensagem original");
});

test("erro de autenticação na mensagem do assistente também", () => {
    const msg = { type: "assistant", error: "authentication_failed", message: { content: [{ type: "text", text: FAILED }] } };
    const out = explainAuthFailure(msg, { name: "Conta atual" });

    assert.match(out.message.content[0].text, /^A conta "Conta atual" saiu do login/);
    assert.ok(out.message.content[0].text.endsWith(FAILED));
});

test("mensagem que não é erro de autenticação passa igual", () => {
    const ok = { type: "result", is_error: false, result: "feito" };
    const other = { type: "result", is_error: true, result: "API Error: 529 overloaded" };

    assert.equal(explainAuthFailure(ok, { name: "aguia" }), ok);
    assert.equal(explainAuthFailure(other, { name: "aguia" }), other);
    assert.equal(explainAuthFailure({ type: "result", is_error: true, result: FAILED }, null).result, FAILED);
});

test("erro solto (exceção do processo) também diz a conta", () => {
    assert.match(explainAuthText(FAILED, { name: "pessoal" }), /^A conta "pessoal" saiu do login/);
    assert.equal(explainAuthText("Conexão caiu", { name: "pessoal" }), "Conexão caiu");
});
