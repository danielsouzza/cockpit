import { Readable } from "node:stream";
import { createInterface } from "node:readline";

/**
 * Client for the OpenCode 1.19.6 server. Bind requests and events to the
 * project directory so a worktree keeps its own configuration and sessions.
 */
export function createOpenCodeClient({ url, directory, username = "opencode", password, fetchImpl = fetch }) {
    async function request(path, { body, signal, events = false, timeout = 15_000, method = body === undefined ? "GET" : "POST" } = {}) {
        const endpoint = new URL(path, url);
        endpoint.searchParams.set("directory", directory);
        const headers = { Accept: events ? "text/event-stream" : "application/json" };
        if (password) headers.Authorization = "Basic " + Buffer.from(`${username}:${password}`).toString("base64");
        if (body !== undefined) headers["Content-Type"] = "application/json";

        const response = await fetchImpl(endpoint, {
            method,
            headers,
            body: body === undefined ? undefined : JSON.stringify(body),
            signal: signal ?? (events || timeout === null ? undefined : AbortSignal.timeout(timeout)),
        });
        if (!response.ok) {
            await response.body?.cancel();
            throw new Error(`OpenCode ${path} returned HTTP ${response.status}`);
        }
        if (events) {
            if (!response.body || !response.headers.get("content-type")?.includes("text/event-stream")) {
                await response.body?.cancel();
                throw new Error("OpenCode did not return an event stream");
            }
            return response.body;
        }
        if (response.status === 204) return;
        return response.json();
    }

    const sessionPath = (id) => `/session/${encodeURIComponent(id)}`;

    return {
        createSession: (options = {}) => request("/session", { body: options }),
        getSession: (id) => request(sessionPath(id)),
        updateSessionPermissions: (id, permission) => request(sessionPath(id), { method: "PATCH", body: { permission } }),
        sessions: () => request("/session"),
        status: () => request("/session/status"),
        messages: (id) => request(`${sessionPath(id)}/message`),
        prompt: (id, prompt) => request(`${sessionPath(id)}/prompt_async`, { body: prompt }),
        commands: () => request("/command"),
        agents: () => request("/agent"),
        runCommand: (id, command) => request(`${sessionPath(id)}/command`, { body: command, timeout: null }),
        abort: (id) => request(`${sessionPath(id)}/abort`, { body: {} }),
        providers: () => request("/provider"),
        setProviderKey: (id, key) => request(`/auth/${encodeURIComponent(id)}`, { method: "PUT", body: { type: "api", key } }),
        removeProviderKey: (id) => request(`/auth/${encodeURIComponent(id)}`, { method: "DELETE" }),
        reloadProviders: () => request("/global/dispose", { body: {} }),
        permissions: () => request("/permission"),
        replyToPermission: (id, reply) => request(`/permission/${encodeURIComponent(id)}/reply`, { body: { reply } }),
        questions: () => request("/question"),
        replyToQuestion: (id, answers) => request(`/question/${encodeURIComponent(id)}/reply`, { body: { answers } }),
        async *events(signal) {
            const stream = Readable.fromWeb(await request("/event", { signal, events: true }));
            const lines = createInterface({ input: stream, crlfDelay: Infinity });
            const data = [];
            try {
                for await (const line of lines) {
                    if (line.startsWith("data:")) {
                        data.push(line.slice(5).replace(/^ /, ""));
                    } else if (!line && data.length) {
                        const event = JSON.parse(data.join("\n"));
                        data.length = 0;
                        yield event;
                    }
                }
            } finally {
                lines.close();
                stream.destroy();
            }
        },
    };
}
