// HTTP do bridge: só o Cockpit (com o token) fala com ele.
import assert from "node:assert/strict";
import { after, before, test } from "node:test";
import { createServer } from "../src/server.mjs";

const calls = [];
const bridge = {
    status: () => ({ state: "qr", qr: "2@abc", number: null, active: false }),
    connect: async () => calls.push(["connect"]),
    logout: async () => calls.push(["logout"]),
    setActive: async (on) => calls.push(["active", on]),
    reply: async (text) => (calls.push(["reply", text]), { sent: true }),
};

let base;
let server;
before(async () => {
    server = createServer({ bridge, token: "segredo", qrToDataUrl: async (qr) => `data:image/png;base64,${qr}` });
    await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
    base = `http://127.0.0.1:${server.address().port}`;
});
after(() => server.close());

const call = (path, { method = "GET", body, token = "segredo" } = {}) =>
    fetch(base + path, {
        method,
        headers: { ...(token && { Authorization: `Bearer ${token}` }), "Content-Type": "application/json" },
        body: body === undefined ? undefined : typeof body === "string" ? body : JSON.stringify(body),
    });

test("sem token, ou com o errado: 401", async () => {
    assert.equal((await call("/status", { token: null })).status, 401);
    assert.equal((await call("/status", { token: "outro" })).status, 401);
    assert.equal((await call("/reply", { method: "POST", body: { text: "x" }, token: "segred" })).status, 401);
});

test("status: o QR vem como imagem pronta pro navegador", async () => {
    const res = await call("/status");
    assert.equal(res.status, 200);
    assert.deepEqual(await res.json(), { state: "qr", qr: "data:image/png;base64,2@abc", number: null, active: false });
});

test("comandos chegam no bridge", async () => {
    calls.length = 0;
    assert.equal((await call("/connect", { method: "POST" })).status, 200);
    assert.equal((await call("/conversation", { method: "POST", body: { active: true } })).status, 200);
    const reply = await call("/reply", { method: "POST", body: { text: "feito" } });
    assert.deepEqual(await reply.json(), { sent: true });
    assert.equal((await call("/logout", { method: "POST" })).status, 200);
    assert.deepEqual(calls, [["connect"], ["active", true], ["reply", "feito"], ["logout"]]);
});

test("pedido inválido: 422 sem chamar o bridge; rota desconhecida: 404", async () => {
    calls.length = 0;
    assert.equal((await call("/reply", { method: "POST", body: { text: "   " } })).status, 422);
    assert.equal((await call("/connect", { method: "POST", body: "{quebrado" })).status, 422);
    assert.equal((await call("/reply", { method: "POST", body: { text: "x".repeat(70 * 1024) } })).status, 422);
    assert.equal((await call("/conversation", { method: "POST", body: { active: "sim" } })).status, 422);
    assert.equal((await call("/nada")).status, 404);
    assert.deepEqual(calls, []);
});
