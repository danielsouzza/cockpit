import fs from "node:fs";

/**
 * Conversa anterior (ao retomar): o SDK não reemite o histórico, então
 * lê o .jsonl. Segue a cadeia parentUuid a partir da última mensagem (ou
 * de `until`, no Rewind) — ramos abandonados ficam de fora, como no CLI.
 *
 * Cada compactação grava um compact_boundary com parentUuid null; o elo
 * para trás fica em logicalParentUuid. A cadeia passa por ele (senão o
 * chat reabria só com o que veio depois da última compactação), e o
 * boundary entra no histórico: o buildTimeline desenha "Conversa
 * compactada" no lugar. O resumo (isCompactSummary) fica de fora.
 *
 * Compactação parcial: o logicalParentUuid pode apontar para mensagem que
 * nunca foi gravada neste arquivo. Aí a cadeia segue pela última mensagem
 * gravada antes do boundary.
 *
 * `limit` conta só mensagens; o caminho para assim que junta todas.
 */
export function readTranscript(file, { until = null, limit = 400 } = {}) {
    let raw;
    try {
        raw = fs.readFileSync(file, "utf8");
    } catch {
        return [];
    }

    const byUuid = new Map();
    const order = new Map(); // uuid -> posição no arquivo
    const messages = []; // user/assistant na ordem do arquivo
    let last = null;
    for (const line of raw.split("\n")) {
        if (!line) continue;
        let e;
        try {
            e = JSON.parse(line);
        } catch {
            continue;
        }
        if (!e.uuid) continue;
        byUuid.set(e.uuid, e);
        order.set(e.uuid, order.size);
        if (e.type === "user" || e.type === "assistant") {
            last = e;
            messages.push(e);
        }
    }

    const parentOf = (e) => {
        if (e.parentUuid) return byUuid.get(e.parentUuid);
        if (!isBoundary(e)) return null;
        if (e.logicalParentUuid && byUuid.has(e.logicalParentUuid)) return byUuid.get(e.logicalParentUuid);
        const at = order.get(e.uuid);
        return messages.findLast((m) => order.get(m.uuid) < at) ?? null;
    };
    if (until) last = byUuid.get(until) ?? last;

    const chain = [];
    const seen = new Set();
    let count = 0;
    for (let e = last; e && !seen.has(e.uuid) && count < limit; e = parentOf(e)) {
        seen.add(e.uuid);
        if (isBoundary(e)) {
            chain.push({ type: "system", subtype: "compact_boundary", uuid: e.uuid, replay: true });
        } else if ((e.type === "user" || e.type === "assistant") && !e.isMeta && !e.isCompactSummary) {
            chain.push({ type: e.type, message: e.message, uuid: e.uuid, parent_tool_use_id: null, replay: true });
            count++;
        }
    }

    return chain.reverse();
}

function isBoundary(e) {
    return e.type === "system" && e.subtype === "compact_boundary";
}
