// Subagente "editor" (Configurações → Projetos). O Laravel manda a definição
// no spawn (app/Domain/Agents/EditorDelegation.php) e aqui vira o que cada
// interface aceita: opções do SDK no chat, flags no terminal. Nada é gravado
// na pasta do projeto. Funções puras, pra dar teste sem o SDK nem o pty.

/** Definição completa (nome, modelo, descrição e prompt); senão não vira subagente. */
const usable = (d) => Boolean(d?.name && d.model && d.description && d.prompt);

const agentOf = (d) => ({ [d.name]: { description: d.description, prompt: d.prompt, model: d.model } });

/** Chat: `agents` + a instrução anexada ao prompt do Claude Code ({} = nada). */
export function chatOptions(d) {
    if (!usable(d)) return {};

    const options = { agents: agentOf(d) };
    if (d.instructions) options.systemPrompt = { type: "preset", preset: "claude_code", append: d.instructions };

    return options;
}

/** Terminal: --agents (JSON) e --append-system-prompt ([] = nada). */
export function cliArgs(d) {
    if (!usable(d)) return [];

    const args = ["--agents", JSON.stringify(agentOf(d))];
    if (d.instructions) args.push("--append-system-prompt", d.instructions);

    return args;
}
