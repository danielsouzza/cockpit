import MarkdownView from '@/Components/MarkdownView';
import { useEffect, useMemo, useRef, useState } from 'react';
import { IconCopy, IconRewind } from './icons';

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

export default function Timeline({ items, draft, busy, focus, onRewind, empty }) {
    const ref = useRef(null);
    const stick = useRef(true);

    useEffect(() => {
        const el = ref.current;
        if (el && stick.current) el.scrollTop = el.scrollHeight;
    });

    const onScroll = () => {
        const el = ref.current;
        stick.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
    };

    const seen = new Set(items.filter((i) => i.kind === 'assistant').map((i) => i.id));
    const drafts = Object.entries(draft).filter(([id]) => !seen.has(id));

    return (
        <div className="cc-scroll" ref={ref} onScroll={onScroll}>
            {items.length === 0 && drafts.length === 0 && !busy ? (
                empty
            ) : (
                <div className="cc-thread">
                    {items.map((item) => {
                        if (item.kind === 'user') return <UserMessage key={item.key} item={item} onRewind={onRewind} />;
                        if (item.kind === 'note') return <div key={item.key} className="cc-note" data-error={item.error ? '' : undefined}>{item.text}</div>;
                        return <AssistantTurn key={item.key} item={item} draft={draft[item.id]} focus={focus} />;
                    })}
                    {drafts.map(([id, blocks]) => (
                        <AssistantTurn key={`draft-${id}`} item={{ blocks: [] }} draft={blocks} focus={focus} />
                    ))}
                    {busy && <Working />}
                </div>
            )}
        </div>
    );
}

const VERBS = ['Pensando', 'Trabalhando', 'Analisando', 'Escrevendo', 'Cozinhando', 'Investigando'];

function Working() {
    const [start] = useState(() => Date.now());
    const [now, setNow] = useState(Date.now());
    const [verb] = useState(() => VERBS[Math.floor(Math.random() * VERBS.length)]);
    useEffect(() => {
        const t = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(t);
    }, []);
    const s = Math.floor((now - start) / 1000);
    return (
        <div className="cc-working">
            <span className="cc-spark">✻</span> {verb}… <span className="cc-dim">({s}s · esc pra parar)</span>
        </div>
    );
}

function UserMessage({ item, onRewind }) {
    const [copied, setCopied] = useState(false);
    const copy = () => {
        navigator.clipboard?.writeText(item.text).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1200);
        });
    };
    return (
        <div className="cc-user">
            {item.files.length > 0 && (
                <div className="cc-user-files">
                    {item.files.map((f, i) => <span key={i} className="cc-file-chip">{f}</span>)}
                </div>
            )}
            {item.text && <div className="cc-user-text">{item.text}</div>}
            <div className="cc-user-actions">
                <button type="button" title={copied ? 'Copiado' : 'Copiar'} onClick={copy}><IconCopy size={13} /></button>
                {onRewind && item.uuid && <button type="button" title="Voltar pra antes desta mensagem" onClick={() => onRewind(item)}><IconRewind size={13} /></button>}
            </div>
        </div>
    );
}

function AssistantTurn({ item, draft, focus }) {
    // Blocos ainda em stream: os de índice depois dos que já chegaram inteiros.
    const pendingDraft = draft
        ? Object.entries(draft)
              .filter(([index]) => Number(index) >= item.blocks.length)
              .map(([, b]) => b)
        : [];

    return (
        <div className="cc-assistant" data-error={item.error ? '' : undefined}>
            {item.blocks.map((block, i) => {
                if (block.type === 'text') return block.text?.trim() ? <div key={i} className="cc-text"><MarkdownView source={block.text} empty="" /></div> : null;
                if (focus) return null;
                if (block.type === 'thinking' && block.thinking) return <Thinking key={i} text={block.thinking} />;
                if (block.type === 'tool') return <ToolRow key={i} tool={block.tool} />;
                return null;
            })}
            {pendingDraft.map((b, i) =>
                b.type === 'thinking' ? (
                    focus ? null : <Thinking key={`d${i}`} text={b.text} live />
                ) : b.text ? (
                    <div key={`d${i}`} className="cc-text"><MarkdownView source={b.text} empty="" /></div>
                ) : null,
            )}
        </div>
    );
}

function Thinking({ text, live }) {
    const [open, setOpen] = useState(false);
    return (
        <div className="cc-thinking">
            <button type="button" onClick={() => setOpen(!open)}>
                <span className="cc-thinking-mark">∴</span> {live ? 'Pensando…' : 'Pensou'} <span className="cc-caret" data-open={open ? '' : undefined}>›</span>
            </button>
            {open && <div className="cc-thinking-body">{text}</div>}
        </div>
    );
}

/* ── Ferramentas ──────────────────────────────────────────────────────── */

const TOOL_LABEL = {
    Read: 'Ler',
    Write: 'Escrever',
    Edit: 'Editar',
    MultiEdit: 'Editar',
    NotebookEdit: 'Editar notebook',
    Bash: 'Bash',
    Glob: 'Buscar arquivos',
    Grep: 'Buscar',
    WebFetch: 'Buscar página',
    WebSearch: 'Pesquisar',
    Task: 'Agente',
    Agent: 'Agente',
    TodoWrite: 'Tarefas',
    Skill: 'Skill',
};

export function toolLabel(name) {
    if (name.startsWith('mcp__')) {
        const [, server, tool] = name.split('__');
        return `${server} › ${tool}`;
    }
    return TOOL_LABEL[name] ?? name;
}

export function toolSummary(name, input = {}) {
    if (name === 'Bash') return input.description || input.command;
    if (['Read', 'Write', 'Edit', 'MultiEdit', 'NotebookEdit'].includes(name)) return shortPath(input.file_path ?? input.notebook_path);
    if (name === 'Glob') return input.pattern;
    if (name === 'Grep') return `${input.pattern}${input.path ? ` em ${shortPath(input.path)}` : ''}`;
    if (name === 'WebFetch') return input.url;
    if (name === 'WebSearch') return input.query;
    if (name === 'Task' || name === 'Agent') return input.description;
    if (name === 'Skill') return input.skill ?? input.command;
    return '';
}

function shortPath(p) {
    if (!p) return '';
    const parts = p.split('/');
    return parts.length > 3 ? parts.slice(-3).join('/') : p;
}

function resultText(result) {
    if (!result) return '';
    const c = result.content;
    if (typeof c === 'string') return c;
    if (Array.isArray(c)) return c.filter((b) => b.type === 'text').map((b) => b.text).join('\n');
    return '';
}

function editStats(name, input) {
    if (name === 'Edit') return diffStats(input.old_string, input.new_string);
    if (name === 'MultiEdit') return (input.edits ?? []).reduce((acc, e) => {
        const s = diffStats(e.old_string, e.new_string);
        return { add: acc.add + s.add, del: acc.del + s.del };
    }, { add: 0, del: 0 });
    if (name === 'Write') return { add: (input.content ?? '').split('\n').length, del: 0 };
    return null;
}

function diffStats(a = '', b = '') {
    return { add: b ? b.split('\n').length : 0, del: a ? a.split('\n').length : 0 };
}

function ToolRow({ tool }) {
    const isTodo = tool.name === 'TodoWrite';
    const isEdit = ['Edit', 'MultiEdit', 'Write'].includes(tool.name);
    const [open, setOpen] = useState(false);
    const status = !tool.result ? 'running' : tool.result.is_error ? 'error' : 'done';
    const stats = editStats(tool.name, tool.input ?? {});

    if (isTodo) return <Todos todos={tool.input?.todos} />;

    return (
        <div className="cc-tool" data-status={status}>
            <button type="button" className="cc-tool-head" onClick={() => setOpen(!open)}>
                <span className="cc-dot" />
                <span className="cc-tool-name">{toolLabel(tool.name)}</span>
                <span className="cc-tool-sum">{toolSummary(tool.name, tool.input)}</span>
                {stats && (
                    <span className="cc-stats">
                        {stats.add > 0 && <span data-add="">+{stats.add}</span>}
                        {stats.del > 0 && <span data-del="">−{stats.del}</span>}
                    </span>
                )}
                {(tool.name === 'Task' || tool.name === 'Agent') && tool.steps > 0 && <span className="cc-dim">{tool.steps} passos</span>}
            </button>
            {open && (
                <div className="cc-tool-body">
                    <ToolInput tool={tool} />
                    {tool.result && !isEdit && <pre className="cc-out" data-error={tool.result.is_error ? '' : undefined}>{resultText(tool.result).slice(0, 30000) || '(sem saída)'}</pre>}
                    {tool.result?.is_error && isEdit && <pre className="cc-out" data-error="">{resultText(tool.result)}</pre>}
                </div>
            )}
        </div>
    );
}

export function ToolInput({ tool }) {
    const input = tool.input ?? {};
    if (tool.name === 'Edit') return <Diff before={input.old_string} after={input.new_string} />;
    if (tool.name === 'MultiEdit') return (input.edits ?? []).map((e, i) => <Diff key={i} before={e.old_string} after={e.new_string} />);
    if (tool.name === 'Write') return <Diff before="" after={(input.content ?? '').slice(0, 30000)} />;
    if (tool.name === 'Bash') return <pre className="cc-in"><span className="cc-dim">$ </span>{input.command}</pre>;
    if (tool.name === 'Read') return null;
    return <pre className="cc-in">{JSON.stringify(input, null, 2)}</pre>;
}

export function Diff({ before = '', after = '' }) {
    const lines = useMemo(() => {
        const out = [];
        if (before) for (const l of before.split('\n')) out.push(['del', l]);
        if (after) for (const l of after.split('\n')) out.push(['add', l]);
        return out;
    }, [before, after]);
    return (
        <pre className="cc-diff">
            {lines.map(([kind, l], i) => (
                <span key={i} data-kind={kind}>
                    <span className="cc-diff-sign">{kind === 'add' ? '+' : '−'}</span>
                    {l}
                    {'\n'}
                </span>
            ))}
        </pre>
    );
}

function Todos({ todos = [] }) {
    return (
        <div className="cc-todos">
            <div className="cc-todos-head">Tarefas</div>
            <ul>
                {todos.map((t, i) => (
                    <li key={i} data-status={t.status}>
                        <span className="cc-todo-box" />
                        {t.status === 'in_progress' ? t.activeForm ?? t.content : t.content}
                    </li>
                ))}
            </ul>
        </div>
    );
}
