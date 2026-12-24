<?php

namespace App\Http\Controllers;

use App\Domain\Assistant\Telegram\TelegramApi;
use App\Domain\Assistant\Telegram\TelegramException;
use App\Domain\Assistant\Telegram\TelegramPoller;
use App\Domain\Assistant\Telegram\TelegramSettings;
use App\Domain\Assistant\Telegram\TelegramTopics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bot do Telegram do assistente, em Configurações (TelegramControl.jsx):
 * token do @BotFather, link de pareamento e interruptores.
 */
class AssistantTelegramController extends Controller
{
    public function __construct(private readonly TelegramSettings $settings, private readonly TelegramTopics $topics) {}

    public function status(): JsonResponse
    {
        $bot = $this->settings->bot();
        $code = $this->settings->pairCode();

        return response()->json([
            'state' => match (true) {
                $bot === null => 'unconfigured',
                ! $this->settings->paired() => 'unpaired',
                default => 'paired',
            },
            'bot' => $bot,
            'chat' => $this->settings->chat() ? ['name' => $this->settings->chat()['name']] : null,
            'link' => $bot && $code ? "https://t.me/{$bot['username']}?start={$code}" : null,
            'conversation' => $this->settings->conversationOn(),
            'notices' => $this->settings->noticesOn(),
            'topics' => $this->settings->paired() ? $this->topics->status() : null,
            'poller' => TelegramPoller::alive(),
        ]);
    }

    public function connect(Request $request): JsonResponse
    {
        $token = trim((string) $request->input('token'));

        if (! preg_match('/^\d+:[\w-]{30,}$/', $token)) {
            return response()->json(['message' => 'Token inválido. Copie o que o @BotFather mandou (123456:ABC…).'], 422);
        }

        try {
            $me = TelegramApi::make($token)->getMe();
        } catch (TelegramException $e) {
            return response()->json(['message' => $e->unauthorized() ? 'O Telegram recusou esse token.' : $e->getMessage()], 422);
        }

        $this->settings->connect($token, $me);

        return $this->status();
    }

    public function conversation(Request $request): JsonResponse
    {
        return $this->toggle($request, 'active', fn (bool $on) => $this->settings->setConversation($on));
    }

    public function notices(Request $request): JsonResponse
    {
        return $this->toggle($request, 'on', fn (bool $on) => $this->settings->setNotices($on));
    }

    public function topics(Request $request): JsonResponse
    {
        if (($this->settings->chat()['id'] ?? 0) <= 0) {
            return response()->json(['message' => 'Pareie um chat privado primeiro.'], 409);
        }
        $options = $request->validate([
            'enabled' => ['required', 'boolean'],
            'auto' => ['required', 'boolean'],
            'selected' => ['present', 'array'],
            'selected.*' => ['integer', 'distinct', 'exists:projects,id'],
        ]);
        $options['selected'] = array_map('intval', $options['selected']);
        if (! $this->topics->configure($options)) {
            return response()->json(['message' => 'Sincronização em andamento. Tente novamente em alguns segundos.'], 409);
        }

        return $this->status();
    }

    public function disconnect(): JsonResponse
    {
        $this->settings->disconnect();

        return $this->status();
    }

    private function toggle(Request $request, string $field, \Closure $apply): JsonResponse
    {
        // fetch(): erro em JSON, não o redirect com erros das rotas web.
        if (! is_bool($request->input($field))) {
            return response()->json(['message' => "{$field} deve ser true ou false."], 422);
        }

        if (! $this->settings->paired()) {
            return response()->json(['message' => 'Pareie o Telegram primeiro.'], 409);
        }

        $apply($request->input($field));

        return $this->status();
    }
}
