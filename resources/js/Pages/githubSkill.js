import { parse } from 'yaml';

export function skillUrl(link) {
    const invalid = new Error('Use um link do GitHub para o SKILL.md ou sua pasta.');
    if (!URL.canParse(link)) throw invalid;
    const url = new URL(link);
    const [owner, repo, kind, ...path] = url.pathname.split('/').filter(Boolean);
    if (!owner || !repo || url.protocol !== 'https:' || url.port || url.username || url.password) throw invalid;

    if (url.hostname === 'github.com') {
        if (!kind) path.push('HEAD', 'SKILL.md');
        else if (kind === 'tree' && path.length) path.push('SKILL.md');
        else if (kind !== 'blob' && kind !== 'raw') throw invalid;
    } else if (url.hostname === 'raw.githubusercontent.com' && kind) {
        path.unshift(kind);
    } else throw invalid;

    if (path.length < 2 || !/^skill\.md$/i.test(path.at(-1))) throw invalid;
    return 'https://raw.githubusercontent.com/' + [owner, repo, ...path].join('/');
}

export function parseSkill(text) {
    const source = text.replace(/\r\n?/g, '\n').trim();
    const lines = source.split('\n');
    let metadata = {};
    let instructions = source;
    if (lines[0] === '---') {
        const end = lines.indexOf('---', 1);
        if (end < 0) throw new Error('O cabeçalho do SKILL.md está incompleto.');
        try {
            metadata = parse(lines.slice(1, end).join('\n'), { maxAliasCount: 0 }) ?? {};
        } catch {
            throw new Error('Não foi possível ler o cabeçalho YAML do SKILL.md.');
        }
        instructions = lines.slice(end + 1).join('\n').trim();
    }
    if (!instructions || source.includes('\0')) throw new Error('O arquivo não contém instruções válidas.');
    const name = typeof metadata.name === 'string' ? metadata.name : instructions.match(/^# +(.+)$/m)?.[1];
    const description = typeof metadata.description === 'string' ? metadata.description : '';
    return { name: name?.trim() ?? '', description: description.trim(), instructions };
}

export async function importSkill(link, signal) {
    const url = skillUrl(link);
    try {
        const response = await fetch(url, {
            credentials: 'omit', redirect: 'error', referrerPolicy: 'no-referrer',
            signal: AbortSignal.any([signal, AbortSignal.timeout(15000)]),
        });
        if (!response.ok) throw new Error('Não foi possível acessar o SKILL.md. Confira o link e se o repositório é público.');
        const decoder = new TextDecoder();
        let text = '';
        for await (const chunk of response.body) {
            text += decoder.decode(chunk, { stream: true });
            if (text.length > 256_000) throw new Error('O arquivo é grande demais para importar.');
        }
        return parseSkill(text + decoder.decode());
    } catch (error) {
        if (error instanceof TypeError || error.name === 'TimeoutError') throw new Error('Falha ao acessar o GitHub. Tente novamente.');
        throw error;
    }
}
