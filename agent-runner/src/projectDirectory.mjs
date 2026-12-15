import { realpath } from "node:fs/promises";
import { homedir } from "node:os";
import path from "node:path";

export const projectRoot = () => realpath(process.env.COCKPIT_PROJECTS_DIR ?? path.join(homedir(), "projects"));

export async function projectDirectory(projectPath) {
    const root = await projectRoot();
    const directory = await realpath(projectPath);
    const relative = path.relative(root, directory);
    if (!relative || relative === ".." || relative.startsWith(`..${path.sep}`) || path.isAbsolute(relative)) {
        throw new Error("Pasta fora da raiz de projetos do Cockpit.");
    }
    return directory;
}


// This is the workspace provisioned by AssistantWorkspace, outside the projects root.
export async function assistantDirectory(input) {
    const candidates = process.env.COCKPIT_ASSISTANT_DIR ? [process.env.COCKPIT_ASSISTANT_DIR]
        : [path.join(homedir(), ".cockpit", "assistant"), path.join(homedir(), ".cockpit", "jarvis")];
    if (!candidates.some((candidate) => path.resolve(candidate) === path.resolve(input ?? ""))) return null;
    const directory = await realpath(input);
    await realpath(path.join(directory, ".cockpit-assistant"));
    return directory;
}
