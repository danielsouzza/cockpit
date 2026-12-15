import test from 'node:test';
import assert from 'node:assert/strict';
import { projectAgent, rememberProjectAgent } from '../../resources/js/Components/chat/projectAgent.js';

test('restaura o último agente por projeto na mesma aba', (t) => {
    const values = new Map();
    globalThis.sessionStorage = { getItem: (key) => values.get(key), setItem: (key, value) => values.set(key, value) };
    t.after(() => { delete globalThis.sessionStorage; });
    assert.equal(projectAgent(1), 'claude');
    rememberProjectAgent(1, 'codex');
    assert.equal(projectAgent(2), 'claude');
    rememberProjectAgent(2, 'opencode');
    assert.equal(projectAgent(1), 'codex');
    rememberProjectAgent(1, 'claude');
    assert.equal(projectAgent(1), 'claude');
    assert.equal(projectAgent(2), 'opencode');
    rememberProjectAgent(2, 'unknown');
    assert.equal(projectAgent(2), 'claude');
});

test('sem armazenamento mantém o padrão e permite trocar de agente', () => {
    assert.doesNotThrow(() => rememberProjectAgent(1, 'codex'));
    assert.equal(projectAgent(1), 'claude');
});
