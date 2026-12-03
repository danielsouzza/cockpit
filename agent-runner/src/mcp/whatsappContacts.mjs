// Ferramentas whatsapp_contatos e whatsapp_enviar do MCP projects: o
// assistente acha um contato e manda mensagem pra outra pessoa quando o
// usuário pede. `api` é o cliente do Cockpit (/api/assistant/whatsapp/*);
// quem envia, com a digitação antes, é o bridge (whatsapp/).

/** Lista "Nome: +número (para: jid)", uma por linha. */
export async function findContacts(api, query) {
    const { contacts } = await api(`whatsapp/contacts?q=${encodeURIComponent(query)}`);
    if (!contacts?.length) return `Nenhum contato com "${query}". Peça o número ao usuário.`;
    return contacts.map((c) => `${c.name ?? "(sem nome)"}: +${c.number} (para: ${c.jid})`).join("\n");
}

/** Envia e confirma com o nome (se salvo) e o número que o WhatsApp usou. */
export async function sendWhatsApp(api, { to, text }) {
    const result = await api("whatsapp/send", { method: "POST", body: JSON.stringify({ to, text }) });
    return `Mensagem enviada para ${result.name ? `${result.name} (+${result.number})` : `+${result.number}`}.`;
}
