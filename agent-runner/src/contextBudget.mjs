// Tamanho da conversa de cada sessão (gasto de tokens). Cada turno relê a
// conversa inteira (do cache, 0,1x; cache frio regrava tudo), então o
// tamanho multiplica o gasto. Quem compacta é o próprio Claude Code; o
// Cockpit manda no spawn quando (config cockpit.context), e aqui vira
// ambiente do `claude` (terminal e chat). Nomes e formatos conferidos no
// binário 2.1.333.

/** Mínimo que o Claude Code aceita pra janela de compactação. */
const MIN_WINDOW = 100000;

/**
 * {window, pct, sleep, min_tokens} → variáveis de ambiente.
 *   window      CLAUDE_CODE_AUTO_COMPACT_WINDOW: compacta perto daqui
 *   pct         CLAUDE_AUTOCOMPACT_PCT_OVERRIDE: em que % da janela (0–100)
 *   sleep       CLAUDE_CODE_SLEEP_COMPACT: ociosa, resume antes de o cache vencer
 *   min_tokens  CLAUDE_CODE_IDLE_COMPACT_MIN_TOKENS: conversa menor não compacta
 */
export function contextEnv(budget) {
    const env = {};
    if (!budget) return env;

    if (budget.tool_search === false) env.ENABLE_TOOL_SEARCH = "false";
    if (budget.enabled === false) {
        env.DISABLE_AUTO_COMPACT = "1";
        return env;
    }

    if (budget.window) env.CLAUDE_CODE_AUTO_COMPACT_WINDOW = String(Math.max(MIN_WINDOW, Math.round(budget.window)));
    if (budget.pct > 0 && budget.pct <= 100) env.CLAUDE_AUTOCOMPACT_PCT_OVERRIDE = String(budget.pct);
    if (budget.sleep) env.CLAUDE_CODE_SLEEP_COMPACT = "1";
    if (budget.min_tokens) env.CLAUDE_CODE_IDLE_COMPACT_MIN_TOKENS = String(Math.round(budget.min_tokens));

    return env;
}

/**
 * O SDK entrega o mesmo aviso de limite mais de uma vez: reporta ao
 * Cockpit uma vez por sessão e texto dentro da janela (ms). Cada relato a
 * mais vira um aviso e um turno do assistente.
 */
export function limitOnce(windowMs) {
    const last = new Map();
    return (sessionId, message, now = Date.now()) => {
        const key = `${sessionId}\u0000${message}`;
        const at = last.get(key);
        if (at !== undefined && now - at <= windowMs) return false;
        last.set(key, now);
        return true;
    };
}
