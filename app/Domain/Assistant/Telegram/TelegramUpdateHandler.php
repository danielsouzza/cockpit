<?php

namespace App\Domain\Assistant\Telegram;

use App\Domain\Agents\Approvals;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\Channels\TurnOrigin;
use App\Domain\Assistant\TranscribeAudio;
use App\Models\AgentSession;
use App\Models\Approval;
use App\Models\Project;
use RuntimeException;

/**
 * Um update do Telegram (mensagem ou botão apertado) → o assistente.
 *
 * Só o chat pareado é ouvido: qualquer um acha um bot pelo @, e o bot
 * executa coisas nesta máquina. Fora dele, só "/start <código>" (o link
 * de Configurações); parear apaga o código, então só entra um chat.
 */
class TelegramUpdateHandler
{
    public const MAX_TEXT = 5000;

    /** Limite da API do Claude por imagem. */
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** Imagem mandada como arquivo (sem compressão): o que o Claude lê. */
    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(
        private readonly TelegramSettings $settings,
        private readonly AssistantWorkspace $assistant,
        private readonly TranscribeAudio $transcriber,
        private readonly Approvals $approvals,
        private readonly TelegramTopics $topics,
        private readonly DispatchSessionService $dispatcher,
    ) {}

    /** Comandos do menu do bot (setMyCommands). */
    public static function commands(): array
    {
        return [
            ['command' => 'parar', 'description' => 'Desligar a conversa'],
            ['command' => 'voltar', 'description' => 'Ligar a conversa'],
            ['command' => 'avisos', 'description' => 'Ligar ou desligar os avisos dos projetos'],
        ];
    }

    /** @param  array<string, mixed>  $update */
    public function handle(TelegramApi $api, array $update): void
    {
        if (isset($update['callback_query'])) {
            $this->button($api, $update['callback_query']);
        } elseif (isset($update['message'])) {
            $this->message($api, $update['message']);
        }
    }

    /** @param  array<string, mixed>  $message */
    private function message(TelegramApi $api, array $message): void
    {
        $chatId = $message['chat']['id'] ?? null;
        $text = trim((string) ($message['text'] ?? ''));

        if (! $this->settings->isPairedChat($chatId)) {
            $this->tryPairing($api, $message, $text);

            return;
        }

        if (isset($message['forum_topic_created']) || isset($message['forum_topic_edited'])) {
            return;
        }

        $thread = $message['message_thread_id'] ?? null;
        $reply = fn (string $t) => $api->sendMessage($chatId, $t, thread: $thread);
        $project = $thread === null ? null : $this->topics->project($thread);
        if ($thread !== null && ! $project) {
            $reply('Tópico sem projeto ativo. Confira a seleção em Configurações do Cockpit.');

            return;
        }

        match (true) {
            $text === '/start' => $reply($this->settings->conversationOn() ? 'Conversa ligada. Pode mandar texto ou áudio.' : 'Conversa desligada. /voltar pra ligar.'),
            $text === '/parar' => $this->switchConversation(false, $reply),
            $text === '/voltar' => $this->switchConversation(true, $reply),
            $text === '/avisos' => $this->switchNotices($reply),
            ! $this->settings->conversationOn() => $reply('Conversa desligada. /voltar pra ligar.'),
            isset($message['voice']) || isset($message['audio']) => $this->voice($api, $chatId, $message['voice'] ?? $message['audio'], $reply, $project),
            ($image = $this->imageOf($message)) !== null => $this->image($api, $chatId, $image, trim((string) ($message['caption'] ?? '')), $reply, $project),
            $text !== '' => $this->text($api, $chatId, $text, $reply, $project),
            default => $reply('Por enquanto, só texto, áudio e imagem.'),
        };
    }

    /** @param  array<string, mixed>  $message */
    private function tryPairing(TelegramApi $api, array $message, string $text): void
    {
        $code = $this->settings->pairCode();

        if ($code === null || ! hash_equals("/start {$code}", $text)) {
            return; // estranho: nem resposta, pra não confirmar que o bot existe
        }

        $from = $message['from'] ?? [];
        $name = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: ($from['username'] ?? 'você');

        $this->settings->pair($message['chat']['id'], $name);
        $api->setMyCommands(self::commands());
        $api->sendMessage($message['chat']['id'], "Pronto, {$name}. Agora é só mandar texto ou áudio pro assistente.");
    }

    private function send(?Project $project, string $text, array $attachments = []): bool
    {
        if (! $project) {
            return $this->assistant->send($text, $attachments);
        }

        $session = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        return $attachments
            ? $this->dispatcher->deliverPrompt($session, $text, $attachments)
            : $this->dispatcher->deliver($session, $text);
    }

    private function text(TelegramApi $api, int|string $chatId, string $text, \Closure $reply, ?Project $project): void
    {
        // "digitando…" é enfeite: Telegram recusando (429, rede) não pode
        // impedir a mensagem de chegar ao assistente.
        rescue(fn () => $api->sendChatAction($chatId), report: false);

        if (! $this->send($project, TurnOrigin::mark('telegram').mb_substr($text, 0, self::MAX_TEXT))) {
            $reply('Não consegui falar com o agente (agent-runner fora do ar?).');
        }
    }

    /** @param  array<string, mixed>  $voice */
    private function voice(TelegramApi $api, int|string $chatId, array $voice, \Closure $reply, ?Project $project): void
    {
        if (($voice['file_size'] ?? 0) > TranscribeAudio::MAX_BYTES) {
            $reply('Áudio grande demais.');

            return;
        }

        // "digitando…" é enfeite: Telegram recusando (429, rede) não pode
        // impedir a mensagem de chegar ao assistente.
        rescue(fn () => $api->sendChatAction($chatId), report: false);

        try {
            $heard = $this->transcriber->transcribe($api->downloadFile($voice['file_id']));
        } catch (RuntimeException $e) {
            $reply("Não transcrevi o áudio: {$e->getMessage()}");

            return;
        }

        if ($heard === '') {
            $reply('Não entendi o áudio.');

            return;
        }

        if (! $this->send($project, TurnOrigin::mark('telegram', audio: true).$heard)) {
            $reply('Não consegui falar com o agente (agent-runner fora do ar?).');
        }
    }

    /**
     * Foto (a maior das versões que o Telegram guarda, sempre JPEG) ou
     * imagem mandada como arquivo.
     *
     * @param  array<string, mixed>  $message
     * @return array{file_id: string, file_size: int, mime: string}|null
     */
    private function imageOf(array $message): ?array
    {
        if (! empty($message['photo'])) {
            $largest = end($message['photo']);

            return ['file_id' => $largest['file_id'], 'file_size' => (int) ($largest['file_size'] ?? 0), 'mime' => 'image/jpeg'];
        }

        $document = $message['document'] ?? null;

        return $document && in_array($document['mime_type'] ?? null, self::IMAGE_MIMES, true)
            ? ['file_id' => $document['file_id'], 'file_size' => (int) ($document['file_size'] ?? 0), 'mime' => $document['mime_type']]
            : null;
    }

    /** @param  array{file_id: string, file_size: int, mime: string}  $image */
    private function image(TelegramApi $api, int|string $chatId, array $image, string $caption, \Closure $reply, ?Project $project): void
    {
        if ($image['file_size'] > self::MAX_IMAGE_BYTES) {
            $reply('Imagem grande demais (até 5 MB).');

            return;
        }

        // "digitando…" é enfeite: Telegram recusando (429, rede) não pode
        // impedir a mensagem de chegar ao assistente.
        rescue(fn () => $api->sendChatAction($chatId), report: false);

        try {
            $data = $api->downloadFile($image['file_id']);
        } catch (TelegramException $e) {
            $reply("Não baixei a imagem: {$e->getMessage()}");

            return;
        }

        $text = TurnOrigin::mark('telegram').mb_substr($caption !== '' ? $caption : '(imagem, sem legenda)', 0, self::MAX_TEXT);

        if (! $this->send($project, $text, [['kind' => 'image', 'mime' => $image['mime'], 'data' => base64_encode($data)]])) {
            $reply('Não consegui falar com o agente (agent-runner fora do ar?).');
        }
    }

    /** @param  array<string, mixed>  $query */
    private function button(TelegramApi $api, array $query): void
    {
        if (! $this->settings->isPairedChat($query['message']['chat']['id'] ?? null)) {
            $api->answerCallbackQuery($query['id']);

            return;
        }

        [$prefix, $id, $action] = array_pad(explode(':', (string) ($query['data'] ?? ''), 3), 3, '');
        $approval = $prefix === 'ap' ? Approval::find((int) $id) : null;
        $thread = $query['message']['message_thread_id'] ?? null;
        if ($thread !== null && (! $approval || $this->topics->project($thread)?->id !== $approval->project_id)) {
            $api->answerCallbackQuery($query['id'], 'Tópico sem vínculo com esse pedido.');

            return;
        }
        $answer = $approval ? TelegramApprovalMessage::for($approval)->answerFor($action) : null;

        if ($answer === null) {
            $api->answerCallbackQuery($query['id'], 'Esse pedido não existe mais.');

            return;
        }

        try {
            $this->approvals->answer($approval, $answer);
            $api->answerCallbackQuery($query['id'], 'Feito.');
        } catch (RuntimeException) {
            $api->answerCallbackQuery($query['id'], 'Esse pedido já foi resolvido.');
        }
    }

    private function switchConversation(bool $on, \Closure $reply): void
    {
        $this->settings->setConversation($on);
        $reply($on ? 'Conversa ligada.' : 'Conversa desligada. Nada mais vai pro assistente; /voltar pra ligar.');
    }

    private function switchNotices(\Closure $reply): void
    {
        $on = ! $this->settings->noticesOn();
        $this->settings->setNotices($on);
        $reply($on ? 'Avisos dos projetos ligados.' : 'Avisos dos projetos desligados.');
    }
}
