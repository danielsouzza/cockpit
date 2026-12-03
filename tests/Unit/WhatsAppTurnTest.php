<?php

use App\Domain\Assistant\WhatsApp\WhatsAppTurn;

// De onde veio o turno do assistente, pelo prompt: só a resposta ao que
// veio do WhatsApp e os avisos dos projetos vão pra lá.
it('classifica o turno pelo prompt', function (?string $prompt, ?string $kind) {
    expect(WhatsAppTurn::kind($prompt))->toBe($kind);
})->with([
    'texto do WhatsApp' => [WhatsAppTurn::TEXT.'como está o Mentor?', 'reply'],
    'nota de voz do WhatsApp' => [WhatsAppTurn::AUDIO.'abre o terminal', 'reply'],
    'aviso de projeto' => ['[Cockpit] O projeto Mentor terminou.', 'notice'],
    'aviso de tarefa' => ['[Cockpit] Tarefa #3 que você mandou pro projeto Mentor terminou.', 'notice'],
    'digitado no Cockpit' => ['como está o Mentor?', null],
    'menção ao WhatsApp no meio' => ['manda no (WhatsApp) depois', null],
    'sem prompt' => [null, null],
]);

it('as marcas são as que chegam no assistente', function () {
    expect(WhatsAppTurn::TEXT)->toBe('(WhatsApp) ')
        ->and(WhatsAppTurn::AUDIO)->toBe('(WhatsApp, áudio transcrito) ');
});
