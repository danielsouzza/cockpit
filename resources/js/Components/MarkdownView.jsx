import DOMPurify from 'dompurify';
import { marked } from 'marked';
import { useMemo } from 'react';

/**
 * Markdown → HTML pra leitura (ex.: o CLAUDE.md global). Sanitizado: o
 * texto pode ter sido escrito por um agente, então nada de script/iframe/
 * handlers vindos dele.
 */
export default function MarkdownView({ source, empty = 'Nada escrito ainda.' }) {
    const html = useMemo(
        () => (source?.trim() ? DOMPurify.sanitize(marked.parse(source, { gfm: true, breaks: false })) : ''),
        [source],
    );

    if (!html) return <p className="muted markdown-view" style={{ margin: 0 }}>{empty}</p>;

    return <div className="markdown-view" dangerouslySetInnerHTML={{ __html: html }} />;
}
