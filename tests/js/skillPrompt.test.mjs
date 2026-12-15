import assert from 'node:assert/strict';
import test from 'node:test';
import { skillPrompt } from '../../resources/js/Components/chat/skillPrompt.js';

const skills = [{ name: 'B', instructions: 'Texto B' }, { name: 'A', instructions: 'Texto A' }];

test('combina as skills na ordem de seleção e inclui o pedido uma vez', () => {
    assert.equal(skillPrompt('Revisar', skills),
        'Use as skills abaixo para este pedido.\n\n## Skill: B\n\nTexto B\n\n## Skill: A\n\nTexto A\n\n## Pedido\n\nRevisar');
});

test('preserva comandos e pedidos sem skills', () => {
    assert.equal(skillPrompt('/help', skills), '/help');
    assert.equal(skillPrompt('Olá', []), 'Olá');
});
