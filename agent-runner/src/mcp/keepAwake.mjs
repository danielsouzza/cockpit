// Ferramenta `keep_awake` do MCP projects: o assistente mantém o
// computador e a tela acordados (ou deixa dormir) quando o usuário pede.
// `api` é o cliente do Cockpit (POST /api/assistant/keep-awake), que
// devolve o status do ajudante do host (bin/cockpit-awake).

/** @returns {Promise<string>} o que ficou valendo, pra o assistente confirmar */
export async function keepAwake(api, { on }) {
    const status = await api("keep-awake", { method: "POST", body: JSON.stringify({ on }) });

    if (status.helper !== "running") {
        return "Pedido guardado, mas o ajudante do host não está rodando: no terminal do computador, rode bin/cockpit awake install (na pasta do Cockpit).";
    }
    if (!on) return "Pronto: o computador pode dormir de novo.";
    if (!status.supported) return `Este sistema (${status.os}) não tem como manter acordado pelo Cockpit: falta o systemd-inhibit.`;
    return `Computador e tela vão ficar acordados (${status.command}, ${status.os}).`;
}
