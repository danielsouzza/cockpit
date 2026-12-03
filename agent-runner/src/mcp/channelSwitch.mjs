// Ferramenta `canal` do MCP projects: o assistente liga e desliga um canal
// (WhatsApp, Telegram) quando o usuário pede. `api` é o cliente do Cockpit
// (POST /api/assistant/channels/{canal}), que devolve o que ficou.

export const CHANNELS = ["whatsapp", "telegram"];

/** @returns {Promise<string>} o que ficou, pra o assistente confirmar */
export async function switchChannel(api, { channel, conversation, notices }) {
    if (!CHANNELS.includes(channel)) {
        throw new Error(`Canal desconhecido: ${channel}. Use ${CHANNELS.join(" ou ")}.`);
    }
    if (conversation === undefined && notices === undefined) {
        throw new Error("Diga o que mudar: conversation e/ou notices.");
    }

    const status = await api(`channels/${channel}`, { method: "POST", body: JSON.stringify({ conversation, notices }) });

    const summary = `${status.label}: conversa ${status.conversation ? "ligada" : "desligada"}, avisos dos projetos ${status.notices ? "ligados" : "desligados"}.`;
    return status.connected ? summary : `${summary} Não está conectado: conecte em Configurações.`;
}
