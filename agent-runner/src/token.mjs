import { readFileSync } from "node:fs";
import { homedir } from "node:os";
import { join } from "node:path";

const TOKEN_FILE = process.env.COCKPIT_HOOK_TOKEN_FILE ?? join(homedir(), ".cockpit", "hook_token");

/**
 * Same shared secret used everywhere in this system (hook script,
 * Laravel -> here, here -> Laravel). One file, one source of truth.
 */
export function loadToken() {
    if (process.env.COCKPIT_HOOK_TOKEN) {
        return process.env.COCKPIT_HOOK_TOKEN.trim();
    }

    try {
        return readFileSync(TOKEN_FILE, "utf8").trim();
    } catch {
        throw new Error(`Could not read hook token from ${TOKEN_FILE} or $COCKPIT_HOOK_TOKEN`);
    }
}
