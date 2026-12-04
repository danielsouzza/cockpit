<?php

namespace App\Http\Controllers;

use App\Domain\Assistant\ApprovalRelay;
use App\Domain\Assistant\AssistantModel;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\VoiceSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

/**
 * Configurações do Cockpit: nome do assistente e o sintetizador de voz
 * dele (navegador, ElevenLabs ou Azure) com a voz.
 */
class SettingsController extends Controller
{
    public function __construct(private VoiceSettings $voice) {}

    public function index(AssistantModel $model): Response
    {
        return Inertia::render('Settings', [
            // Do Claude Code, com a versão de hoje (AssistantModel).
            'assistantModels' => $model->options(),
            'voice' => $this->voice->current(),
            'providers' => collect(VoiceSettings::PROVIDERS)->map(fn ($p) => [
                'id' => $p,
                'label' => ['browser' => 'Navegador', 'elevenlabs' => 'ElevenLabs', 'azure' => 'Azure'][$p],
                'available' => $this->voice->available($p),
            ])->values(),
        ]);
    }

    public function updateAssistant(Request $request, AssistantWorkspace $assistant, AssistantModel $model): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN \'-]*$/u'],
            'answer_approvals' => ['sometimes', 'boolean'],
            'model' => ['sometimes', 'nullable', Rule::in(AssistantModel::values())],
        ], [
            'name.regex' => 'Use letras, números, espaço, hífen ou apóstrofo.',
            'model.in' => 'Esse modelo não está entre os que o Claude Code oferece à conta.',
        ]);

        if ($data['name'] !== AssistantWorkspace::name()) {
            $assistant->rename($data['name']);
        }

        if (array_key_exists('answer_approvals', $data)) {
            ApprovalRelay::setEnabled((bool) $data['answer_approvals']);
        }

        if (array_key_exists('model', $data)) {
            $model->change($data['model']);
        }

        return back();
    }

    public function updateVoice(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(VoiceSettings::PROVIDERS)],
            'voice' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $this->voice->save($data['provider'], $data['voice'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['provider' => $e->getMessage()]);
        }

        return back();
    }

    /** Vozes de um provedor do servidor (o navegador lista as dele no front). */
    public function voices(Request $request): JsonResponse
    {
        $provider = (string) $request->query('provider');

        if (! in_array($provider, VoiceSettings::PROVIDERS, true) || ! $this->voice->available($provider)) {
            return response()->json(['message' => 'Provedor indisponível.'], 422);
        }

        try {
            return response()->json(['voices' => $this->voice->voices($provider)]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }
}
