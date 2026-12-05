import assert from "node:assert/strict";
import test from "node:test";
import { setTurnPermissions } from "../src/openCodeChat.mjs";

test("Auto allows Bash and edits, then Plano and Build restore their approval rules", async () => {
    const permission = [];
    const client = {
        getSession: async () => ({ permission }),
        agents: async () => [
            { name: "build", permission: [{ permission: "bash", pattern: "git push *", action: "deny" }] },
            { name: "plan", permission: [{ permission: "edit", pattern: "*", action: "deny" }] },
        ],
        updateSessionPermissions: async (_id, rules) => permission.push(...rules),
    };
    const actions = () => ["bash", "edit"].map((tool) =>
        permission.findLast((rule) => rule.permission === tool && rule.pattern === "*").action,
    );

    await setTurnPermissions(client, "session", "auto", "build");
    assert.deepEqual(actions(), ["allow", "allow"]);
    assert.deepEqual(permission.findLast((rule) => rule.permission === "bash"), {
        permission: "bash", pattern: "git push *", action: "deny",
    });
    const count = permission.length;
    await setTurnPermissions(client, "session", "auto", "build");
    assert.equal(permission.length, count);

    await setTurnPermissions(client, "session", "plan", "plan");
    assert.deepEqual(actions(), ["ask", "deny"]);
    await setTurnPermissions(client, "session", "build", "build");
    assert.deepEqual(actions(), ["ask", "ask"]);
});
