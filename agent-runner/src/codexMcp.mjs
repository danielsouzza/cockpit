import { fileURLToPath } from "node:url";

export function projectMcp(directory) {
    return { mcp_servers: { cockpit: {
        command: process.execPath,
        args: [fileURLToPath(new URL("./mcp/cockpit.mjs", import.meta.url))],
        cwd: directory,
        env_vars: ["COCKPIT_URL", "COCKPIT_AGENT_RUNNER_PORT", "COCKPIT_HOOK_TOKEN_FILE", "COCKPIT_HOOK_TOKEN"],
        tool_timeout_sec: 120,
    } } };
}

export async function codexMcpStatus(rpc, threadId) {
    const servers = [];
    let cursor;
    do {
        const page = await rpc.call("mcpServerStatus/list", { threadId, cursor });
        for (const server of page.data) {
            const tools = Object.keys(server.tools ?? {}).sort();
            servers.push({
                name: server.name, tools, error: server.toolsError,
                status: server.runtimeStatus ?? (tools.length ? "connected" : "unknown"),
            });
        }
        cursor = page.nextCursor;
    } while (cursor);
    return servers;
}
