// Qual projeto o assistente quis dizer: nunca chuta (ambíguo = pergunta),
// e a instância ganha quando o pedido cita a branch dela.
import assert from "node:assert/strict";
import { test } from "node:test";
import { apiError, pickProject } from "../src/mcp/pickProject.mjs";

const NAV = { id: 1, name: "Navegante", is_instance: false };
const NAV_LOGIN = { id: 2, name: "Navegante — hotfix login", project: "Navegante", branch: "hotfix-login", is_instance: true };
const API = { id: 3, name: "API", is_instance: false };
const SITE = { id: 4, name: "Site", is_instance: false };
const SITE_API = { id: 5, name: "Site — api v2", project: "Site", branch: "api-v2", is_instance: true };
const ALL = [NAV, NAV_LOGIN, API, SITE, SITE_API];

test("pelo id e pelo nome exato", () => {
    assert.equal(pickProject(ALL, "3").project, API);
    assert.equal(pickProject(ALL, "navegante").project, NAV);
    assert.equal(pickProject(ALL, "Navegante hotfix login").project, NAV_LOGIN);
});

test("nome exato ganha de outro que também contém a palavra", () => {
    const GATEWAY = { id: 6, name: "API Gateway", is_instance: false };
    assert.equal(pickProject([API, GATEWAY], "api").project, API);
    assert.equal(pickProject([API, GATEWAY], "api gateway").project, GATEWAY);
});

test("nome do projeto sem citar branch: o projeto, não a instância", () => {
    assert.equal(pickProject(ALL, "o navegante").project, NAV);
});

test("cita a branch: a instância", () => {
    assert.equal(pickProject(ALL, "navegante do login").project, NAV_LOGIN);
});

test("a palavra casa com um projeto e com a branch de outro: pergunta", () => {
    assert.deepEqual(pickProject(ALL, "manda pro api v2").ambiguous?.map((p) => p.id), [3, 5]);
});

test("nada parecido, ou vazio", () => {
    assert.equal(pickProject(ALL, "financeiro").none, true);
    assert.equal(pickProject(ALL, "  ").empty, true);
    assert.equal(pickProject(ALL, undefined).empty, true);
});

test("dois com o mesmo nome: pergunta", () => {
    assert.equal(pickProject([NAV, { id: 9, name: "Navegante", is_instance: false }], "navegante").ambiguous.length, 2);
});

test("palavras curtas e de ligação não contam", () => {
    assert.equal(pickProject(ALL, "pro do da").none, true);
});

test("erro da API vira frase", () => {
    assert.equal(apiError(422, { message: "Conta não encontrada." }, "trocar a conta"), "Conta não encontrada.");
    assert.equal(apiError(404, { message: "" }, "ver o projeto"), "O Cockpit recusou ver o projeto (HTTP 404).");
    assert.match(apiError(500, { message: "Server Error" }, "abrir o PR"), /^O Cockpit falhou ao abrir o PR \(HTTP 500\)\. Tente de novo/);
    assert.match(apiError(502, { message: "agent-runner fora do ar" }, "reiniciar"), /HTTP 502\): agent-runner fora do ar/);
    assert.equal(apiError(409, null, "teclar"), "O Cockpit recusou teclar (HTTP 409).");
});
