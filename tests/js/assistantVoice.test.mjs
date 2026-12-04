// Lógica do dock do assistente que não depende de React: de onde veio o
// turno, qual turno pendente o prompt confirma, quando falar a resposta,
// como partir a fala e como ressincronizar depois de um evento perdido.
// Roda com `node --test tests/js` (sem build).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { applyResync, channelOrigin, matchPending, speechChunks, speechDecision } from '../../resources/js/assistant/voiceLogic.js';

test('origem do turno pela marca do prompt', () => {
    assert.equal(channelOrigin('(WhatsApp) oi'), 'whatsapp');
    assert.equal(channelOrigin('(WhatsApp, áudio transcrito) abre o terminal'), 'whatsapp');
    assert.equal(channelOrigin('(Telegram) e aí'), 'telegram');
    assert.equal(channelOrigin('[Cockpit] Tarefa #3 terminou.'), null);
    assert.equal(channelOrigin('como está o Navegante?'), null);
    assert.equal(channelOrigin(null), null);
    // Só a marca no começo: citar o canal no meio do pedido não é mensagem de lá.
    assert.equal(channelOrigin('o que chegou no (WhatsApp) ontem?'), null);
});

const pending = (you, status = 'sending') => ({ id: you, you, status, steps: [] });

test('o prompt confirma o pendente com o mesmo texto, não o primeiro da fila', () => {
    const turns = [pending('roda os testes'), pending('abre o PR', 'queued')];
    assert.equal(matchPending(turns, 'abre o PR'), 1);
    assert.equal(matchPending(turns, '  roda os testes  '), 0);
});

test('aviso do Cockpit ou mensagem de canal não confirma o seu pendente', () => {
    const turns = [pending('roda os testes')];
    assert.equal(matchPending(turns, '[Cockpit] Tarefa #3 terminou.'), -1);
    assert.equal(matchPending(turns, '(WhatsApp) oi'), -1);
});

test('turno já confirmado não é confirmado de novo', () => {
    assert.equal(matchPending([{ ...pending('oi'), status: 'working' }], 'oi'), -1);
});

test('falar: pedido da tela sim; canal nunca; mudo nunca; microfone aberto = depois', () => {
    assert.equal(speechDecision({ summary: 'como está o Navegante?', muted: false, listening: false }), 'now');
    assert.equal(speechDecision({ summary: '[Cockpit] Tarefa #3 terminou.', muted: false, listening: false }), 'now');
    assert.equal(speechDecision({ summary: '(WhatsApp) como está?', muted: false, listening: false }), 'never');
    assert.equal(speechDecision({ summary: '(Telegram) oi', muted: false, listening: true }), 'never');
    assert.equal(speechDecision({ summary: 'oi', muted: true, listening: false }), 'never');
    assert.equal(speechDecision({ summary: 'oi', muted: false, listening: true }), 'later');
});

test('fala em frases curtas (o Chrome corta fala longa sem avisar)', () => {
    const text = 'Rodei os testes. Passaram todos, 42 no total! Quer que eu abra o PR? ' + 'palavra '.repeat(80).trim() + '.';
    const chunks = speechChunks(text, 120);
    // Frases curtas juntas até o limite; a frase longa quebra entre palavras.
    assert.equal(chunks[0], 'Rodei os testes. Passaram todos, 42 no total! Quer que eu abra o PR?');
    assert.ok(chunks.length > 2);
    assert.ok(chunks.every((c) => c.length <= 120), chunks.map((c) => c.length).join(','));
    assert.equal(chunks.join(' ').replace(/\s+/g, ' '), text.replace(/\s+/g, ' '));
});

test('frase que cabe não é cortada no meio', () => {
    assert.deepEqual(speechChunks('Primeira frase aqui. Segunda frase um pouco maior que a primeira.', 40), ['Primeira frase aqui.', 'Segunda frase um pouco maior que a', 'primeira.']);
});

test('fala vazia não vira pedaço', () => {
    assert.deepEqual(speechChunks('   '), []);
    assert.deepEqual(speechChunks('Ok.'), ['Ok.']);
});

const NOW = 1_000_000;

test('ressincronizar: assistente parado fecha o turno que ficou "Pensando…"', () => {
    const turns = [{ id: 'a', you: 'oi', status: 'working', startedAt: NOW - 5000, steps: [] }];
    const [t] = applyResync(turns, { status: 'idle', summary: 'oi' }, NOW);
    assert.equal(t.status, 'done');
    assert.equal(t.endedAt, NOW);
});

test('ressincronizar: pedido que nunca chegou ao assistente vira erro (não fica "Enviando…" pra sempre)', () => {
    const turns = [{ id: 'a', you: 'oi', status: 'sending', startedAt: NOW - 90_000, steps: [] }, { id: 'b', you: 'já', status: 'sending', startedAt: NOW - 2000, steps: [] }];
    const [old, fresh] = applyResync(turns, { status: 'awaiting_review', summary: 'outra coisa' }, NOW);
    assert.equal(old.status, 'error');
    assert.match(old.error, /não chegou/);
    assert.equal(fresh.status, 'sending');
});

test('ressincronizar: rodando sem turno na tela abre um', () => {
    const turns = applyResync([], { status: 'running', summary: 'roda os testes', activity: 'Rodando comando' }, NOW);
    assert.equal(turns.length, 1);
    assert.equal(turns[0].status, 'working');
    assert.equal(turns[0].you, 'roda os testes');
});

test('ressincronizar: rodando com turno na tela não duplica', () => {
    const turns = [{ id: 'a', you: 'oi', status: 'working', startedAt: NOW - 1000, steps: [] }];
    assert.equal(applyResync(turns, { status: 'running', summary: 'oi' }, NOW).length, 1);
});

test('ditado que caiu: mostra o que tinha entendido, sem enviar pela metade', async () => {
    const { lostDictationMessage, transientDictationError } = await import('../../resources/js/assistant/voiceLogic.js');
    assert.match(lostDictationMessage('  roda os   testes do '), /«roda os testes do»/);
    assert.equal(lostDictationMessage(''), 'O ditado caiu no meio. Fale de novo.');
    assert.equal(transientDictationError('closed'), true);
    assert.equal(transientDictationError('cut'), true);
    assert.equal(transientDictationError('not-allowed'), false);
    assert.equal(transientDictationError('unauthorized'), false);
});
