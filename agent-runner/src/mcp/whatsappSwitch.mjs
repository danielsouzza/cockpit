// Ferramenta `whatsapp` do MCP projects: o assistente liga e desliga o
// canal WhatsApp quando o usuário pede. `api` é o cliente do Cockpit
// (POST /api/assistant/whatsapp), que devolve o status do bridge.

/** @returns {Promise<string>} o que ficou, pra o assistente confirmar */
export async function switchWhatsApp(api, { conversation, notices }) {
    if (conversation === undefined && notices === undefined) {
        throw new Error("Diga o que mudar: conversation e/ou notices.");
    }

    const status = await api("whatsapp", { method: "POST", body: JSON.stringify({ conversation, notices }) });

    const summary = `WhatsApp: conversa ${status.active ? "ligada" : "desligada"}, avisos dos projetos ${status.notices ? "ligados" : "desligados"}.`;
    return status.state === "connected" ? summary : `${summary} O número não está conectado: conecte em Configurações.`;
}
