/**
 * Uso da conta que o Claude Code manda no `rate_limit_event` (o mesmo que o
 * painel de uso da extensão do VSCode mostra): janelas de 5h e semanal,
 * fração usada (0–1, pode passar de 1), quando volta (epoch em segundos),
 * o status do servidor e o maior limiar de aviso que passou.
 *
 * O Cockpit usa pra mostrar o uso e pra compactar as conversas grandes
 * antes de a conta acabar (a troca de conta regrava o contexto inteiro).
 */
const WINDOWS = ["five_hour", "seven_day"];

/** rate_limit_info → {status, five_hour?, seven_day?}, ou null sem janela útil. */
export function usageOf(info) {
    if (!info) return null;

    const usage = { status: info.status ?? null };
    const windows = info.unifiedWindows ?? {};

    for (const name of WINDOWS) {
        // CLI sem unifiedWindows: só a janela que está limitando, no topo.
        const raw = windows[name] ?? (info.rateLimitType === name ? { utilization: info.utilization, resetsAt: info.resetsAt, status: info.status } : null);
        const window = windowOf(raw);
        if (window) usage[name] = window;
    }

    return WINDOWS.some((name) => usage[name]) ? usage : null;
}

function windowOf(raw) {
    if (!raw || typeof raw.utilization !== "number" || !Number.isInteger(raw.resetsAt)) return null;

    return {
        utilization: Math.round(raw.utilization * 100) / 100,
        resets_at: raw.resetsAt,
        status: raw.status ?? null,
        surpassed_threshold: raw.surpassedThreshold ?? null,
    };
}

/** true quando o uso desta sessão mudou desde o último repasse. */
export function changedOnly() {
    const last = new Map();

    return (key, usage) => {
        const json = JSON.stringify(usage);
        if (last.get(key) === json) return false;
        last.set(key, json);
        return true;
    };
}
