/**
 * Erro de autenticação do Claude Code ("Failed to authenticate: this login
 * reached its time limit...") não diz de qual conta é. Aqui ele ganha o
 * nome da conta do Cockpit (e o e-mail) e onde entrar de novo. Devolve uma
 * cópia; mensagem que não é esse erro volta igual.
 */
const AUTH_FAILED = /Failed to authenticate/i;

/** O mesmo aviso para um texto solto (erro que o pump pega como exceção). */
export function explainAuthText(text, who) {
    if (!who?.name || typeof text !== "string" || !AUTH_FAILED.test(text)) return text;
    return `A conta "${who.name}"${who.email ? ` (${who.email})` : ""} saiu do login. Entre de novo nela em Configurações › Contas do Claude (botão Entrar).\n\n${text}`;
}

export function explainAuthFailure(msg, who) {
    if (!who?.name) return msg;

    const lead = (text) => explainAuthText(text, who);

    if (msg?.type === "result" && msg.is_error && typeof msg.result === "string" && AUTH_FAILED.test(msg.result)) {
        return { ...msg, result: lead(msg.result) };
    }

    if (msg?.type === "assistant" && Array.isArray(msg.message?.content)) {
        const content = msg.message.content;
        if (!content.some((b) => b.type === "text" && AUTH_FAILED.test(b.text ?? ""))) return msg;
        return {
            ...msg,
            message: { ...msg.message, content: content.map((b) => (b.type === "text" && AUTH_FAILED.test(b.text ?? "") ? { ...b, text: lead(b.text) } : b)) },
        };
    }

    return msg;
}
