import assert from 'node:assert/strict';
import test from 'node:test';
import { skillUrl, importSkill, parseSkill } from '../../resources/js/Pages/githubSkill.js';

test('links de pasta, arquivo e raw apontam para o mesmo Markdown', () => {
    const raw = 'https://raw.githubusercontent.com/org/repo/main/demo/SKILL.md';
    assert.equal(skillUrl('https://github.com/org/repo/tree/main/demo/'), raw);
    assert.equal(skillUrl('https://github.com/org/repo/blob/main/demo/SKILL.md?plain=1#L2'), raw);
    assert.equal(skillUrl(raw), raw);
    assert.throws(() => skillUrl('https://github.com.example.org/org/repo'));
    assert.throws(() => skillUrl('https://github.com/org/repo/blob/main/script.sh'));
});

test('importa metadados e mantém o Markdown do corpo', async (t) => {
    t.mock.method(globalThis, 'fetch', async () => new Response('---\nname: demo\ndescription: >\n  texto\n  longo\n---\n# Teste\n---\nFim'));
    assert.deepEqual(await importSkill('https://github.com/org/repo', new AbortController().signal),
        { name: 'demo', description: 'texto longo', instructions: '# Teste\n---\nFim' });
});

test('aceita Markdown simples e recusa arquivos vazios ou incompletos', () => {
    assert.equal(parseSkill('# Título\r\nTexto').name, 'Título');
    assert.throws(() => parseSkill('---\nname: a'));
    assert.throws(() => parseSkill('---\nname: a\n---'));
});
