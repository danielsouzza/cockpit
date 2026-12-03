<?php

use App\Domain\Assistant\Channels\TurnOrigin;
use App\Domain\Assistant\Telegram\TelegramChannel;

// De onde veio o turno do assistente, pelo prompt: a resposta ao que veio
// de um canal volta pra ele; avisos dos projetos vão pra todos.
it('classifica o turno pelo prompt', function (?string $prompt, ?string $kind, ?string $channel) {
    $origin = TurnOrigin::parse($prompt);

    expect($origin?->kind)->toBe($kind)->and($origin?->channel)->toBe($channel);
})->with([
    'texto do WhatsApp' => ['(WhatsApp) como está o Mentor?', 'reply', 'whatsapp'],
    'nota de voz do WhatsApp' => ['(WhatsApp, áudio transcrito) abre o terminal', 'reply', 'whatsapp'],
    'texto do Telegram' => ['(Telegram) como está o Mentor?', 'reply', 'telegram'],
    'nota de voz do Telegram' => ['(Telegram, áudio transcrito) abre o terminal', 'reply', 'telegram'],
    'aviso de projeto' => ['[Cockpit] O projeto Mentor terminou.', 'notice', null],
    'digitado no Cockpit' => ['como está o Mentor?', null, null],
    'menção a um canal no meio' => ['manda no (Telegram) depois', null, null],
    'sem prompt' => [null, null, null],
]);

it('as marcas são as que chegam no assistente', function () {
    expect(TurnOrigin::mark('whatsapp'))->toBe('(WhatsApp) ')
        ->and(TurnOrigin::mark('whatsapp', audio: true))->toBe('(WhatsApp, áudio transcrito) ')
        ->and(TurnOrigin::mark('telegram'))->toBe('(Telegram) ');
});

it('canal desconhecido não gera marca', function () {
    TurnOrigin::mark('sms');
})->throws(InvalidArgumentException::class);

it('quebra a mensagem longa do Telegram em pedaços de até 4096, de preferência na linha', function () {
    $text = str_repeat("linha de texto\n", 400); // 6000 caracteres

    $chunks = TelegramChannel::chunks($text);

    expect($chunks)->toHaveCount(2)
        ->and(mb_strlen($chunks[0]))->toBeLessThanOrEqual(4096)
        ->and($chunks[0])->toEndWith('linha de texto')
        ->and(implode("\n", $chunks))->toBe($text);
});

it('mensagem curta vai inteira', function () {
    expect(TelegramChannel::chunks('oi'))->toBe(['oi']);
});
