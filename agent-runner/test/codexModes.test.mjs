import assert from "node:assert/strict";
import test from "node:test";
import { codexModes, codexTurnOptions } from "../src/codexModes.mjs";

test("Auto grants full access and resets both policies when leaving Auto", () => {
    const session = { modes: codexModes(false, [{ mode: "plan" }]), model: "test", effort: "low" };
    const auto = codexTurnOptions(session, "autoFull");
    assert.equal(auto.approvalPolicy, "never");
    assert.equal(auto.collaborationMode.mode, "default");
    assert.deepEqual(auto.sandboxPolicy, { type: "dangerFullAccess" });
    for (const mode of ["default", "plan", "auto", "unknown"]) {
        const next = codexTurnOptions(session, mode);
        assert.equal(next.approvalPolicy, "on-request");
        assert.equal(next.sandboxPolicy.type, "workspaceWrite");
        assert.equal(next.sandboxPolicy.networkAccess, false);
        assert.deepEqual(next.sandboxPolicy.writableRoots, []);
        assert.equal(next.collaborationMode.mode, mode === "plan" ? "plan" : "default");
    }
});

test("Auto works without plan support and is unavailable in the assistant", () => {
    assert.deepEqual(codexTurnOptions({ modes: codexModes(false, []) }, "autoFull"), { approvalPolicy: "never", sandboxPolicy: { type: "dangerFullAccess" } });
    const modes = codexModes(true, []);
    assert.ok(!modes.includes("autoFull"));
    assert.deepEqual(codexTurnOptions({ modes }, "autoFull"), {});
});
