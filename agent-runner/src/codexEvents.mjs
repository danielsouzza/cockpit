export function codexItem(item) {
    const { id, type } = item;
    if (type === "userMessage") return {
        kind: "user", key: id,
        text: item.content.filter((input) => input.type === "text").map((input) => input.text).join("\n"),
        files: item.content.filter((input) => ["image", "localImage"].includes(input.type)).map(() => "Imagem"),
    };
    let blocks;
    if (type === "agentMessage" || type === "plan") blocks = [{ type: "text", text: item.text }];
    else if (type === "reasoning") blocks = [{ type: "thinking", thinking: [...(item.summary ?? []), ...(item.content ?? [])].join("\n") }];
    else {
        const name = type === "commandExecution" ? "Bash" : type === "fileChange" ? "Patch" : item.tool ?? type;
        const input = name === "Bash" ? { command: item.command } : name === "Patch" ? { changes: item.changes }
            : item.arguments ?? { query: item.query, path: item.path };
        const result = item.status === "inProgress" ? null : {
            is_error: ["failed", "declined", "interrupted"].includes(item.status),
            content: item.aggregatedOutput ?? item.error?.message ?? JSON.stringify(item.result ?? item.contentItems ?? ""),
        };
        blocks = [{ type: "tool", tool: { name, input, result } }];
    }
    return { kind: "assistant", key: id, id, blocks };
}

export function codexRequest({ id, method, params }, items) {
    switch (method) {
        case "item/tool/requestUserInput":
            return {
                id,
                questions: params.questions.map((question) => ({
                    ...question, options: question.options ?? [], multiple: false, custom: true, secret: question.isSecret,
                })),
            };
        case "item/commandExecution/requestApproval":
            return { id, toolName: "Bash", input: { command: params.command }, reason: params.reason, simple: true };
        case "item/fileChange/requestApproval":
            return { id, toolName: "Patch", input: { changes: items.get(params.itemId)?.changes ?? [] }, reason: params.reason, simple: true };
        case "item/permissions/requestApproval":
            return { id, toolName: "Permissões", input: params.permissions, reason: params.reason, simple: true };
        default:
            return null;
    }
}

export function codexDecision({ method, params }, message) {
    if (method === "item/tool/requestUserInput") {
        if (message.type !== "question_answer" || !Array.isArray(message.answers)
            || message.answers.length !== params.questions.length
            || !message.answers.every((answers) => Array.isArray(answers) && answers.every((answer) => typeof answer === "string"))) {
            throw new Error("Resposta inválida.");
        }
        return { answers: Object.fromEntries(params.questions.map(({ id }, i) => [id, { answers: message.answers[i] }])) };
    }
    if (message.type !== "permission_answer" || !["allow", "deny"].includes(message.behavior)) {
        throw new Error("Decisão inválida.");
    }
    const allow = message.behavior === "allow";
    if (method === "item/permissions/requestApproval") {
        return { permissions: allow ? params.permissions : {}, scope: "turn" };
    }
    return { decision: allow ? "accept" : "decline" };
}
