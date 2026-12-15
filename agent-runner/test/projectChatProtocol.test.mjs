import assert from "node:assert/strict";
import { EventEmitter } from "node:events";
import test from "node:test";
import { adaptSocket, claudeFrames, openCodeAdapter, validateAttachments } from "../src/projectChatProtocol.mjs";
import { codexDecision, codexItem, codexRequest } from "../src/codexEvents.mjs";

test("Claude emits versioned history, stream and approval events for its original session", () => {
    const ws = new EventEmitter();
    Object.assign(ws, { OPEN: 1, readyState: 1 });
    const frames = [];
    ws.send = (data) => frames.push(JSON.parse(data));
    const driver = adaptSocket(ws, "claude", (frame) => claudeFrames(frame, "231", { streamId: "message-7" }));
    const request = { id: "approval-1", toolName: "Bash", input: { command: "git status" } };
    driver.send(JSON.stringify({ type: "hello", history: [], pending: [request], state: { busy: true } }));
    driver.send(JSON.stringify({ type: "sdk", msg: { type: "stream_event", event: { type: "content_block_delta", index: 0, delta: { text: "Olá" } } } }));
    driver.send(JSON.stringify({ type: "permission_resolved", id: request.id }));
    assert.equal(frames[0].version, 1);
    assert.equal(frames[0].session, "231");
    assert.deepEqual(frames[0].pending, [request]);
    assert.equal(frames[1].type, "draft_delta");
    assert.equal(frames[1].text, "Olá");
    assert.equal(frames[2].id, request.id);
});

test("OpenCode snapshots recover existing messages, requests and quota retry on reconnect", () => {
    const snapshot = {
        type: "snapshot", session: "ses_project", busy: true, retry: { message: "Quota exceeded", next: 100 },
        messages: [
            { info: { id: "msg_1", role: "user" }, parts: [{ type: "text", text: "Olá" }] },
            { info: { id: "msg_2", role: "assistant" }, parts: [{ type: "tool", tool: "bash", state: { status: "completed", output: "ok" } }] },
        ],
        permissions: [{ id: "per_1", permission: "bash", patterns: ["git status"] }],
        questions: [{ id: "que_1", questions: [{ question: "Continuar?", options: [{ label: "Sim" }] }] }],
    };
    const connect = () => {
        const adapt = openCodeAdapter();
        adapt({ type: "models", models: [{ providerID: "opencode", modelID: "model", name: "Modelo", supportsImage: true }] });
        adapt({ type: "commands", commands: [{ name: "review" }] });
        return adapt(snapshot)[0];
    };
    const frame = connect();
    assert.deepEqual(connect(), frame);
    assert.equal(frame.items[0].text, "Olá");
    assert.equal(frame.items[1].blocks[0].tool.result.content, "ok");
    assert.deepEqual(frame.state.models[0].attachments, ["text", "image"]);
    assert.equal(frame.state.retry.message, "Quota exceeded");
    assert.deepEqual(frame.pending.map(({ id }) => id), ["per_1", "que_1"]);
    const [idle] = openCodeAdapter()({ ...snapshot, busy: false, retry: null, permissions: [], questions: [] });
    assert.equal(idle.state.busy, false);
    assert.deepEqual(idle.pending, []);
});

test("Codex maps file diffs, questions and scoped approval decisions", () => {
    const changes = [{ path: "test.txt", diff: "@@ -1 +1 @@\n-before\n+after" }];
    const item = { type: "fileChange", id: "file-1", changes, status: "inProgress" };
    const approval = { id: 12, method: "item/fileChange/requestApproval", params: { itemId: item.id, threadId: "thread-a" } };
    assert.deepEqual(codexRequest(approval, new Map([[item.id, item]])).input.changes, changes);
    assert.deepEqual(codexDecision(approval, { type: "permission_answer", behavior: "deny" }), { decision: "decline" });
    assert.equal(codexItem({ ...item, status: "failed" }).blocks[0].tool.result.is_error, true);
    const question = {
        id: 18, method: "item/tool/requestUserInput",
        params: { questions: [{ id: "choice", question: "Continuar?", options: null }] },
    };
    assert.deepEqual(codexRequest(question).questions[0].options, []);
    assert.deepEqual(codexDecision(question, { type: "question_answer", answers: [["Sim"]] }), {
        answers: { choice: { answers: ["Sim"] } },
    });
    assert.throws(() => codexDecision(question, { type: "question_answer", answers: [] }), /inválida/);
});

test("attachment validation rejects unsupported formats before starting a turn", () => {
    assert.throws(() => validateAttachments([{ kind: "pdf", data: "YQ==" }], ["text", "image"]), /incompatível/);
    assert.throws(() => validateAttachments([{ kind: "image", mime: "image/svg+xml", data: "YQ==" }], ["image"]), /incompatível/);
    assert.throws(() => validateAttachments([{ kind: "image", mime: "image/png", data: "?=" }], ["image"]), /inválido/);
    assert.doesNotThrow(() => validateAttachments([{ kind: "text", data: "Olá" }], ["text"]));
});
