import test from 'node:test';
import assert from 'node:assert/strict';
import { deliveryShortcut, nextPrompt, finishPrompt, sendLivePrompt } from '../../resources/js/Components/chat/promptDelivery.js';

test('atalhos preservam o recorte de texto selecionado', () => {
    const event = { ctrlKey: true, key: 'x', target: { selectionStart: 0, selectionEnd: 0 } };
    assert.equal(deliveryShortcut(event), 'live');
    event.target.selectionEnd = 3;
    assert.equal(deliveryShortcut(event), undefined);
    assert.equal(deliveryShortcut({ ...event, key: 's' }), 'queue');
});

test('entrega em ordem, somente na sessão livre, e mantém o pedido em caso de falha', () => {
    const idle = { ready: true, busy: false };
    const queue = ['um', 'dois'].map((text) => ({ url: 'a', message: { text } }));
    assert.equal(nextPrompt(queue, 'a', { ...idle, busy: true }), undefined);
    assert.equal(nextPrompt(queue, 'b', idle), undefined);
    assert.equal(nextPrompt(queue, 'a', idle, true), undefined);
    const first = nextPrompt(queue, 'a', idle);
    assert.equal(first.message.text, 'um');
    const failed = finishPrompt(queue, first, false);
    assert.equal(failed.length, 2);
    assert.equal(nextPrompt(failed, 'a', idle), undefined);
    assert.equal(nextPrompt(finishPrompt(queue, first, true), 'a', idle).message.text, 'dois');
});

test('envio ao runner anterior usa a mesma sessão, sem token na URL HTTP', async (t) => {
    t.mock.method(globalThis, 'fetch', async (url, options) => {
        assert.equal(url.href, 'https://example.org/sessions/12/prompt');
        assert.equal(options.headers.Authorization, 'Bearer abc');
        assert.equal(JSON.parse(options.body).text, 'Olá');
        return Response.json({ ok: true });
    });
    assert.equal(await sendLivePrompt('wss://example.org/ws/chat/v1/claude/12?token=abc', { text: 'Olá' }), true);
});
