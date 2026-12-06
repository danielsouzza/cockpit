/**
 * Lista de conversas da ferramenta `chat`, curta pra gastar pouco
 * contexto: uma por linha, "*" na atual, o começo do id (que `trocar`
 * aceita), o título e a idade.
 */
export function describeConversations(conversations, now = Date.now()) {
    if (conversations.length === 0) return "Nenhuma conversa nesta pasta.";

    return conversations.map((c) => `${c.current ? "*" : "-"} ${c.id.slice(0, 8)} · ${c.title} · ${age(c.modified, now)}`).join("\n");
}

function age(modified, now) {
    if (!modified) return "?";
    const minutes = Math.max(0, Math.round((now - modified) / 60_000));
    if (minutes < 60) return `${minutes}min`;
    if (minutes < 24 * 60) return `${Math.round(minutes / 60)}h`;
    return `${Math.round(minutes / (24 * 60))}d`;
}
