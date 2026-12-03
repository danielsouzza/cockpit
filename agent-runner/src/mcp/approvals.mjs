// Ferramentas pedidos_pendentes e responder_pedido do MCP projects: com a
// chave ligada em Configurações, o assistente conta ao usuário o que um
// projeto está pedindo (plano, permissão, pergunta) e responde quando o
// usuário manda. `api` é o cliente do Cockpit (/api/assistant/approvals).

const KIND = { plan: "plano pra aprovar", permission: "permissão", question: "pergunta" };

/** Regra de "permitir sempre", como o Claude mostra: Bash(composer test). */
function suggestionText(suggestion) {
    const rule = suggestion?.rules?.[0];
    if (!rule) return null;
    return rule.ruleContent ? `${rule.toolName}(${rule.ruleContent})` : rule.toolName;
}

function describe(approval) {
    const input = approval.payload?.tool_input ?? {};
    const head = `Pedido #${approval.id} · ${approval.project?.name ?? "?"} · ${KIND[approval.kind] ?? approval.kind}`;

    if (approval.kind === "plan") return `${head}:\n${input.plan ?? ""}`;

    if (approval.kind === "question") {
        const lines = (input.questions ?? []).map((q) => `- ${q.question} Opções: ${(q.options ?? []).map((o) => o.label).join(" | ")}${q.multiSelect ? " (pode mais de uma)" : ""}`);
        return `${head}:\n${lines.join("\n")}`;
    }

    const detail = input.command ?? input.file_path ?? input.url ?? null;
    const always = suggestionText(approval.payload?.permission_suggestions?.[0]);
    return `${head}: ${approval.tool_name}${detail ? `: ${detail}` : ""}${always ? ` (dá pra permitir sempre: ${always})` : ""}`;
}

/** Os pedidos esperando o usuário, um por bloco. */
export async function describeApprovals(api) {
    const { approvals } = await api("approvals");
    if (!approvals?.length) return "Nenhum pedido esperando o usuário.";
    return approvals.map(describe).join("\n\n");
}

/**
 * Responde um pedido como o usuário mandou. decisao: aprovar|negar;
 * sempre: permissão "permitir sempre" (a 1ª sugestão do Claude);
 * respostas: {pergunta: resposta} da pergunta; comentario: motivo.
 */
export async function answerApproval(api, { pedido, decisao, sempre, respostas, comentario }) {
    const body = {
        decision: decisao === "aprovar" ? "allow" : "deny",
        ...(comentario ? { message: comentario } : {}),
        ...(sempre ? { suggestion: 0 } : {}),
        ...(respostas ? { answers: respostas } : {}),
    };
    const { result } = await api(`approvals/${pedido}/answer`, { method: "POST", body: JSON.stringify(body) });
    return result;
}
