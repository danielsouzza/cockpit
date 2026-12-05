import assert from "node:assert/strict";
import test from "node:test";
import { createOpenCodeClient } from "../src/opencodeClient.mjs";

test("scopes requests to the worktree and accepts an asynchronous prompt", async () => {
    const client = createOpenCodeClient({
        url: "http://127.0.0.1:4096",
        directory: "/projects/cockpit feature",
        password: "test-password",
        fetchImpl: async (url, options) => {
            assert.equal(url.pathname, "/session/session-123/prompt_async");
            assert.equal(url.searchParams.get("directory"), "/projects/cockpit feature");
            assert.equal(options.method, "POST");
            assert.equal(options.headers.Authorization, "Basic " + Buffer.from("opencode:test-password").toString("base64"));
            assert.deepEqual(JSON.parse(options.body), { parts: [{ type: "text", text: "Implement the plan" }] });
            return new Response(null, { status: 204 });
        },
    });

    await client.prompt("session-123", { parts: [{ type: "text", text: "Implement the plan" }] });
});

test("reads fragmented events and closes the stream when the caller stops", async () => {
    let cancelled = false;
    const encoder = new TextEncoder();
    const body = new ReadableStream({
        start(controller) {
            controller.enqueue(encoder.encode(': keepalive\r\ndata: {"type":\r'));
            controller.enqueue(encoder.encode('\ndata: "server.connected"}\r\n\r\n'));
        },
        cancel() {
            cancelled = true;
        },
    });
    const client = createOpenCodeClient({
        url: "http://127.0.0.1:4096",
        directory: "/projects/cockpit",
        fetchImpl: async () => new Response(body, { headers: { "Content-Type": "text/event-stream" } }),
    });

    for await (const event of client.events()) {
        assert.deepEqual(event, { type: "server.connected" });
        break;
    }
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(cancelled, true);
});
