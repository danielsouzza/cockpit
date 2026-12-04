// Uso da conta: o Claude Code manda no rate_limit_event quanto das janelas
// de 5h e semanal já foi (o mesmo que o painel da extensão do VSCode
// mostra). O runner repassa ao Cockpit só quando muda.
import assert from "node:assert/strict";
import { test } from "node:test";
import { changedOnly, usageOf } from "../src/usage.mjs";

// Formato real (Claude Code 2.1.333, conta logada, 04/12).
const REAL = {
    status: "allowed",
    resetsAt: 1796402400,
    rateLimitType: "five_hour",
    overageStatus: "rejected",
    isUsingOverage: false,
    unifiedWindows: {
        five_hour: { utilization: 0.09, resetsAt: 1796402400, status: "allowed" },
        seven_day: { utilization: 0.01, resetsAt: 1796976000, status: "allowed" },
    },
};

test("janelas de 5h e semanal, em fração, com reset e status", () => {
    assert.deepEqual(usageOf(REAL), {
        status: "allowed",
        five_hour: { utilization: 0.09, resets_at: 1796402400, status: "allowed", surpassed_threshold: null },
        seven_day: { utilization: 0.01, resets_at: 1796976000, status: "allowed", surpassed_threshold: null },
    });
});

test("aviso do servidor traz o limiar que passou", () => {
    const info = { status: "allowed_warning", unifiedWindows: { five_hour: { utilization: 0.912, resetsAt: 10, status: "allowed_warning", surpassedThreshold: 0.9 } } };

    assert.deepEqual(usageOf(info), {
        status: "allowed_warning",
        five_hour: { utilization: 0.91, resets_at: 10, status: "allowed_warning", surpassed_threshold: 0.9 },
    });
});

test("sem unifiedWindows (CLI antigo): a janela do topo", () => {
    assert.deepEqual(usageOf({ status: "allowed", rateLimitType: "seven_day", utilization: 0.5, resetsAt: 20 }), {
        status: "allowed",
        seven_day: { utilization: 0.5, resets_at: 20, status: "allowed", surpassed_threshold: null },
    });
});

test("janela sem número, sem reset ou de outro tipo fica de fora; nada útil = null", () => {
    assert.equal(usageOf(null), null);
    assert.equal(usageOf({ status: "allowed" }), null);
    assert.equal(usageOf({ status: "allowed", rateLimitType: "overage", utilization: 0.4, resetsAt: 5 }), null);
    assert.equal(usageOf({ status: "allowed", unifiedWindows: { five_hour: { utilization: "x", resetsAt: 1 } } }), null);
    assert.equal(usageOf({ status: "allowed", unifiedWindows: { five_hour: { utilization: 0.2 } } }), null);
});

test("repassa só quando muda, por sessão", () => {
    const changed = changedOnly();
    const a = usageOf(REAL);

    assert.equal(changed("1", a), true);
    assert.equal(changed("1", usageOf(REAL)), false);
    assert.equal(changed("2", a), true);
    assert.equal(changed("1", { ...a, status: "allowed_warning" }), true);
    assert.equal(changed("1", a), true);
});
