import assert from "node:assert/strict";
import test from "node:test";
import { projectMcp, codexMcpStatus } from "../src/codexMcp.mjs";

test("Cockpit MCP uses the project directory and passes environment names only", () => {
    const { cockpit } = projectMcp("/projects/web app").mcp_servers;
    assert.equal(cockpit.cwd, "/projects/web app");
    assert.match(cockpit.args[0], /\/mcp\/cockpit\.mjs$/);
    assert.equal(cockpit.env, undefined);
    assert.ok(cockpit.env_vars.includes("COCKPIT_AGENT_RUNNER_PORT"));
});

test("MCP inventory is scoped to the current thread and returns tool names without config", async () => {
    const rpc = { async call(method, { threadId, cursor }) {
        assert.equal(method, "mcpServerStatus/list");
        assert.equal(threadId, "thread-a");
        return cursor ? { data: [{ name: "other", runtimeStatus: "failed", toolsError: "offline" }] }
            : { data: [{ name: "cockpit", tools: { preview_snapshot: {} }, httpUrl: "private" }], nextCursor: "2" };
    } };
    const [cockpit, other] = await codexMcpStatus(rpc, "thread-a");
    assert.deepEqual(cockpit.tools, ["preview_snapshot"]);
    assert.equal(cockpit.status, "connected");
    assert.equal(cockpit.httpUrl, undefined);
    assert.equal(other.error, "offline");
    assert.equal(other.status, "failed");
});
