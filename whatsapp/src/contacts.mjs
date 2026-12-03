// Contatos do WhatsApp para o assistente achar a quem mandar: os nomes que
// a pessoa salvou no celular chegam pela sincronização do app
// (contacts.upsert, em partes: nome salvo, nome do perfil, número). Só
// pessoas: grupo, broadcast e contato sem número ficam de fora.

const normalize = (s) =>
    String(s ?? "")
        .normalize("NFD")
        .replace(/\p{Diacritic}/gu, "")
        .toLowerCase()
        .trim();

/** jid de número (…@s.whatsapp.net) do contato, ou null. */
function phoneJid(contact) {
    if (contact.id?.endsWith("@s.whatsapp.net")) return contact.id.replace(/:\d+@/, "@");
    if (contact.phoneNumber?.endsWith("@s.whatsapp.net")) return contact.phoneNumber.replace(/:\d+@/, "@");
    return null;
}

/**
 * @param {{load: () => object[], save: (list: object[]) => void}} store
 */
export function createContacts(store) {
    const byJid = new Map();
    for (const c of store.load() ?? []) {
        const jid = phoneJid(c);
        if (jid) byJid.set(jid, c);
    }

    const view = (jid, c) => ({ name: c.name || c.notify || c.verifiedName || null, number: jid.split("@")[0], jid });

    return {
        count: () => byJid.size,

        upsert(list) {
            for (const c of list ?? []) {
                const jid = phoneJid(c);
                if (!jid) continue;
                const merged = { ...byJid.get(jid) };
                for (const key of ["name", "notify", "verifiedName"]) if (c[key]) merged[key] = c[key];
                byJid.set(jid, { ...merged, id: jid });
            }
            store.save([...byJid.values()]);
        },

        /** Por nome salvo, nome do perfil ou pedaço do número (4+ dígitos). */
        search(query) {
            const text = normalize(query).replace(/[^a-z ]/g, "").trim();
            const digits = String(query ?? "").replace(/\D/g, "");
            return [...byJid.entries()]
                .map(([jid, c]) => view(jid, c))
                .filter((c) => {
                    if (text) return normalize(c.name).includes(text);
                    if (digits.length >= 4) return c.number.includes(digits);
                    return !digits;
                })
                .sort((a, b) => normalize(a.name).localeCompare(normalize(b.name)));
        },
    };
}

/**
 * Formas de escrever no WhatsApp um número ditado, na ordem de tentativa.
 * Sem "+" e com 10 ou 11 dígitos, é Brasil sem o DDI. No Brasil, o mesmo celular pode
 * estar no WhatsApp com ou sem o nono dígito: as duas formas.
 */
export function phoneCandidates(input) {
    let digits = String(input ?? "").replace(/\D/g, "");
    if (digits.length < 8) return [];
    const hasCountry = String(input).trim().startsWith("+");
    if (!hasCountry && (digits.length === 10 || digits.length === 11)) digits = `55${digits}`;
    if (!digits.startsWith("55")) return [digits];
    if (digits.length === 13 && digits[4] === "9") return [digits, digits.slice(0, 4) + digits.slice(5)];
    if (digits.length === 12) return [digits, `${digits.slice(0, 4)}9${digits.slice(4)}`];
    return [digits];
}
