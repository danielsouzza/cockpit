/**
 * Qual projeto o assistente quis dizer, pelo id ou por um nome falado.
 * Nome exato ganha; senão, as palavras do pedido que aparecem no nome (e,
 * na instância, na branch). Empate entre o projeto e as instâncias dele só
 * pelo nome do projeto = o projeto; a instância ganha quando o pedido cita
 * a branch dela. Ambíguo ou vazio = pergunta, nunca chuta.
 */
const STOP = new Set(["dos", "das", "nos", "nas", "pro", "pra", "para", "com", "que", "uma", "the", "projeto", "instancia", "branch"]);

export const normalize = (s) =>
    String(s ?? "")
        .normalize("NFD")
        .replace(/\p{Diacritic}/gu, "")
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, " ")
        .trim();

const label = (p) => normalize(p.is_instance ? `${p.project} ${p.branch ?? p.name}` : p.name);
const words = (s) => normalize(s).split(" ").filter((w) => w.length >= 3 && !STOP.has(w));

/** @returns {{project?: object, ambiguous?: object[], none?: true, empty?: true}} */
export function pickProject(projects, ref) {
    const wanted = normalize(ref);
    if (!wanted) return { empty: true };

    const byId = projects.find((p) => String(p.id) === String(ref).trim());
    if (byId) return { project: byId };

    const exact = projects.filter((p) => normalize(p.name) === wanted || label(p) === wanted);
    if (exact.length === 1) return { project: exact[0] };

    const asked = words(ref);
    const scored = projects
        .map((p) => ({ p, score: asked.filter((w) => label(p).split(" ").includes(w)).length }))
        .filter((x) => x.score > 0);
    if (!scored.length) return { none: true };

    const best = Math.max(...scored.map((x) => x.score));
    const top = scored.filter((x) => x.score === best).map((x) => x.p);
    if (top.length === 1) return { project: top[0] };

    // "navegante": o projeto e as instâncias dele empatam pelo nome → o projeto,
    // a menos que o pedido cite a branch de alguma instância.
    const main = top.filter((p) => !p.is_instance);
    const citesBranch = top.some((p) => p.is_instance && words(p.branch ?? "").some((w) => asked.includes(w)));
    if (main.length === 1 && !citesBranch) return { project: main[0] };

    return { ambiguous: top };
}

/** Erro da API do Cockpit em frase que o modelo entende (nunca vazio nem "Server Error"). */
export function apiError(status, json, path) {
    const message = typeof json?.message === "string" ? json.message.trim() : "";
    if (status >= 500) return `O Cockpit falhou ao ${path} (HTTP ${status})${message && message !== "Server Error" ? `: ${message}` : ""}. Tente de novo; se repetir, avise o usuário.`;
    return message || `O Cockpit recusou ${path} (HTTP ${status}).`;
}
