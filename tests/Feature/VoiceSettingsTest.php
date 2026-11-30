<?php

use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\VoiceSettings;
use App\Models\Integration;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

function azureVoices(): array
{
    return [
        ['ShortName' => 'pt-BR-FranciscaNeural', 'LocalName' => 'Francisca', 'Locale' => 'pt-BR', 'Gender' => 'Female'],
        ['ShortName' => 'pt-BR-AntonioNeural', 'LocalName' => 'Antônio', 'Locale' => 'pt-BR', 'Gender' => 'Male'],
        ['ShortName' => 'en-US-JennyNeural', 'LocalName' => 'Jenny', 'Locale' => 'en-US', 'Gender' => 'Female'],
    ];
}

it('conecta a Azure validando chave e região', function () {
    Http::fake(['https://brazilsouth.tts.speech.microsoft.com/cognitiveservices/voices/list' => Http::response(azureVoices())]);

    $this->post(route('integrations.store'), ['driver' => 'azure', 'name' => 'Azure', 'token' => 'k1', 'region' => 'brazilsouth'])
        ->assertSessionHasNoErrors();

    $azure = Integration::where('driver', 'azure')->first();
    expect($azure->credentials)->toBe('k1')->and($azure->external_user_id)->toBe('brazilsouth');
    Http::assertSent(fn ($r) => $r->hasHeader('Ocp-Apim-Subscription-Key', 'k1'));
});

it('exige região pra Azure', function () {
    $this->post(route('integrations.store'), ['driver' => 'azure', 'name' => 'Azure', 'token' => 'k1'])
        ->assertSessionHasErrors('region');
});

it('lista só vozes em português da Azure', function () {
    Integration::create(['driver' => 'azure', 'name' => 'Azure', 'credentials' => 'k1', 'external_user_id' => 'eastus']);
    Http::fake(['https://eastus.tts.speech.microsoft.com/*' => Http::response(azureVoices())]);

    $this->getJson(route('settings.voices', ['provider' => 'azure']))
        ->assertOk()
        ->assertJsonCount(2, 'voices')
        ->assertJsonPath('voices.0.id', 'pt-BR-AntonioNeural');
});

it('salva Azure e fala com a voz escolhida', function () {
    Integration::create(['driver' => 'azure', 'name' => 'Azure', 'credentials' => 'k1', 'external_user_id' => 'eastus']);
    Http::fake(['https://eastus.tts.speech.microsoft.com/cognitiveservices/v1' => Http::response('MP3', 200)]);

    $this->put(route('settings.voice.update'), ['provider' => 'azure', 'voice' => 'pt-BR-AntonioNeural'])->assertSessionHasNoErrors();

    $this->postJson(route('assistant.speech'), ['text' => 'Olá & tchau'])
        ->assertOk()
        ->assertHeader('Content-Type', 'audio/mpeg');

    Http::assertSent(fn ($r) => str_contains($r->body(), '<voice name="pt-BR-AntonioNeural">Olá &amp; tchau</voice>')
        && $r->hasHeader('X-Microsoft-OutputFormat', 'audio-24khz-48kbitrate-mono-mp3'));
});

it('não deixa escolher provedor desconectado e volta pro navegador se desconectar', function () {
    $this->put(route('settings.voice.update'), ['provider' => 'azure'])->assertSessionHasErrors('provider');

    Setting::put('assistant.voice', ['provider' => 'azure', 'voice' => 'pt-BR-AntonioNeural']);

    $this->postJson(route('assistant.speech'), ['text' => 'oi'])->assertNoContent();
    $this->get(route('settings.index'))->assertOk();
    expect(app(VoiceSettings::class)->current())->toBe(['provider' => 'browser', 'voice' => null]);
});

it('navegador escolhido: o servidor não sintetiza', function () {
    Integration::create(['driver' => 'elevenlabs', 'name' => 'EL', 'credentials' => 'sk']);
    Http::fake();
    Setting::put('assistant.voice', ['provider' => 'browser', 'voice' => 'Microsoft Francisca Online']);

    $this->postJson(route('assistant.speech'), ['text' => 'oi'])->assertNoContent();
    Http::assertNothingSent();
});

it('renomeia o assistente: tela, persona e espaço interno', function () {
    $dir = sys_get_temp_dir().'/assistant-'.uniqid();
    config(['cockpit.assistant.dir' => $dir, 'cockpit.assistant.name' => 'Assistente']);
    $workspace = app(AssistantWorkspace::class);
    $workspace->ensure();
    file_put_contents("{$dir}/CLAUDE.md", file_get_contents("{$dir}/CLAUDE.md")."\nNota minha: Assistentes não, só o Assistente.\n");

    $this->put(route('settings.assistant.update'), ['name' => 'Pete'])->assertSessionHasNoErrors();

    expect(AssistantWorkspace::name())->toBe('Pete')
        ->and(file_get_contents("{$dir}/CLAUDE.md"))->toContain('Você é Pete')->toContain('Assistentes não, só o Pete')
        ->and(Project::where('kind', 'assistant')->value('name'))->toBe('Pete');

    $this->put(route('settings.assistant.update'), ['name' => '<script>'])->assertSessionHasErrors('name');
    File::deleteDirectory($dir);
});
