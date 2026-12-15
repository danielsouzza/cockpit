/**
 * Mensagens do SDK → itens de tela. O CLI manda cada bloco de uma resposta
 * como mensagem própria (mesmo message.id): junta. tool_result (que vem
 * como mensagem "user") vai pro card da ferramenta, não vira balão.
 */
export function buildTimeline(history) {
    const items = [];
    const tools = new Map();
    let lastAssistant = null;

    for (const msg of history) {
        if (msg.parent_tool_use_id) {
            // Subagente: conta passos dentro do card do Task/Agent.
            const parent = tools.get(msg.parent_tool_use_id);
            if (parent && msg.type === 'assistant') parent.steps = (parent.steps ?? 0) + (msg.message?.content ?? []).filter((b) => b.type === 'tool_use').length;
            continue;
        }

        if (msg.type === 'assistant') {
            const id = msg.message?.id;
            if (!lastAssistant || lastAssistant.id !== id) {
                lastAssistant = { kind: 'assistant', id, key: msg.uuid ?? id, blocks: [], error: msg.error };
                items.push(lastAssistant);
            }
            for (const block of msg.message?.content ?? []) {
                if (block.type === 'tool_use') {
                    const tool = { ...block, result: null };
                    tools.set(block.id, tool);
                    lastAssistant.blocks.push({ type: 'tool', tool });
                } else {
                    lastAssistant.blocks.push(block);
                }
            }
            continue;
        }

        if (msg.type === 'user') {
            const content = msg.message?.content;
            const blocks = typeof content === 'string' ? [{ type: 'text', text: content }] : (content ?? []);
            for (const r of blocks.filter((b) => b.type === 'tool_result')) {
                const tool = tools.get(r.tool_use_id);
                if (tool) tool.result = r;
            }
            const human = blocks.filter((b) => b.type === 'text' || b.type === 'image' || b.type === 'document');
            if (!human.length) continue;

            lastAssistant = null;
            const text = human.filter((b) => b.type === 'text').map((b) => b.text).join('\n');
            const out = text.match(/<local-command-stdout>([\s\S]*?)<\/local-command-stdout>/);
            if (out) {
                if (out[1].trim()) items.push({ kind: 'note', key: msg.uuid, text: stripAnsi(out[1]) });
                continue;
            }
            if (/<command-name>/.test(text)) {
                const name = text.match(/<command-name>(.*?)<\/command-name>/)?.[1];
                const args = text.match(/<command-args>([\s\S]*?)<\/command-args>/)?.[1];
                items.push({ kind: 'user', key: msg.uuid, uuid: msg.uuid, text: [name, args].filter(Boolean).join(' '), files: [] });
                continue;
            }
            if (/^<(system-reminder|local-command-caveat)>/.test(text.trim())) continue;
            const files = human.filter((b) => b.type !== 'text').map((b) => (b.type === 'image' ? 'imagem' : b.title ?? 'PDF'));
            const inline = [...text.matchAll(/<file name="([^"]+)">/g)].map((m) => m[1]);
            const clean = text.replace(/<file name="[^"]+">[\s\S]*?<\/file>\n?/g, '').trim();
            items.push({ kind: 'user', key: msg.uuid, uuid: msg.uuid, text: clean, files: [...files, ...inline] });
            continue;
        }

        if (msg.type === 'result') {
            lastAssistant = null;
            if (msg.is_error && msg.subtype !== 'error_during_execution') items.push({ kind: 'note', key: msg.uuid, text: msg.result || msg.subtype, error: true });
            continue;
        }

        if (msg.type === 'system' && msg.subtype === 'compact_boundary') {
            items.push({ kind: 'note', key: msg.uuid, text: 'Conversa compactada' });
            lastAssistant = null;
        }
    }
    return items;
}

function stripAnsi(s) {
    return s.replace(/\x1b\[[0-9;]*m/g, '');
}
