import os from "node:os";
import path from "node:path";

/**
 * Pasta onde o Claude Code grava os transcripts de um projeto:
 * ~/.claude/projects/<cwd com todo caractere que não é letra ou número
 * trocado por "-">. Não é só a barra: "/Users/eu/.cockpit/assistant" vira
 * "-Users-eu--cockpit-assistant" e "novo_mentor" vira "novo-mentor".
 */
export function claudeProjectDir(projectPath) {
    return path.join(os.homedir(), ".claude", "projects", projectPath.replace(/[^a-zA-Z0-9]/g, "-"));
}
