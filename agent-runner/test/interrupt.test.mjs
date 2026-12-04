// Interromper um turno: no chat, a interrupção do SDK; no terminal, Esc. Nos
// dois, o Cockpit é avisado (o hook Stop não roda numa interrupção).
import assert from "node:assert/strict";
import { test } from "node:test";
import { interruptSession, interrupts } from "../src/interrupt.mjs";

function deps({ chat = true, ok = true } = {}) {
    const calls = { interruptChat: [], writeToSession: [], report: [] };
    return {
        calls,
        getChat: (id) => (chat ? { id } : undefined),
        interruptChat: async (id) => (calls.interruptChat.push(id), ok),
        writeToSession: (id, data) => (calls.writeToSession.push([id, data]), ok),
        report: (id) => calls.report.push(id),
    };
}

test("chat: interrompe pelo SDK e avisa o Cockpit", async () => {
    const d = deps();
    assert.equal(await interruptSession("7", d), true);
    assert.deepEqual(d.calls, { interruptChat: ["7"], writeToSession: [], report: ["7"] });
});

test("terminal: Esc e avisa o Cockpit", async () => {
    const d = deps({ chat: false });
    assert.equal(await interruptSession("7", d), true);
    assert.deepEqual(d.calls, { interruptChat: [], writeToSession: [["7", "\x1b"]], report: ["7"] });
});

test("sem processo: não avisa", async () => {
    const d = deps({ chat: false, ok: false });
    assert.equal(await interruptSession("7", d), false);
    assert.deepEqual(d.calls.report, []);
});

test("teclas que interrompem", () => {
    assert.equal(interrupts(["esc"]), true);
    assert.equal(interrupts(["down", "ctrl-c"]), true);
    assert.equal(interrupts(["enter", "1"]), false);
    assert.equal(interrupts(undefined), false);
});
