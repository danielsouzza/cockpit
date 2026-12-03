<?php

namespace App\Domain\Assistant\Telegram;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * O bot do Telegram do assistente, no banco (Setting):
 *
 * - assistant.telegram: token (criptografado), bot, código de pareamento,
 *   o chat pareado e os interruptores (conversa, avisos);
 * - assistant.telegram.offset: o próximo update a pedir (só o poller grava);
 * - assistant.telegram.approvals: pedido → mensagem com os botões.
 *
 * Chaves separadas porque o poller e a tela gravam ao mesmo tempo.
 */
class TelegramSettings
{
    private const KEY = 'assistant.telegram';

    private const OFFSET = 'assistant.telegram.offset';

    private const APPROVALS = 'assistant.telegram.approvals';

    public function token(): ?string
    {
        $token = $this->read()['token'] ?? null;

        return $token ? Crypt::decryptString($token) : null;
    }

    /** O cliente com o token salvo; null sem bot configurado. */
    public function api(): ?TelegramApi
    {
        $token = $this->token();

        return $token ? TelegramApi::make($token) : null;
    }

    /** @return array{id: int, username: string, name: string}|null */
    public function bot(): ?array
    {
        return $this->read()['bot'] ?? null;
    }

    /** @return array{id: int, name: string}|null */
    public function chat(): ?array
    {
        return $this->read()['chat'] ?? null;
    }

    public function paired(): bool
    {
        return $this->chat() !== null;
    }

    public function isPairedChat(int|string|null $chatId): bool
    {
        return $chatId !== null && (string) ($this->chat()['id'] ?? '') === (string) $chatId;
    }

    public function pairCode(): ?string
    {
        return $this->read()['pair_code'] ?? null;
    }

    public function conversationOn(): bool
    {
        return $this->paired() && ($this->read()['conversation'] ?? true);
    }

    public function noticesOn(): bool
    {
        return $this->conversationOn() && ($this->read()['notices'] ?? true);
    }

    /**
     * Bot novo (token validado pelo getMe): esquece o chat do anterior e
     * gera outro código, que só o link do Cockpit leva.
     *
     * @param  array{id: int, username: string, first_name?: string}  $me
     */
    public function connect(string $token, array $me): void
    {
        Setting::put(self::KEY, [
            'token' => Crypt::encryptString($token),
            'bot' => ['id' => $me['id'], 'username' => $me['username'], 'name' => $me['first_name'] ?? $me['username']],
            'pair_code' => Str::random(24),
        ]);
        Setting::put(self::OFFSET, 0);
        Setting::put(self::APPROVALS, []);
    }

    public function pair(int|string $chatId, string $name): void
    {
        $this->write(['chat' => ['id' => $chatId, 'name' => $name], 'pair_code' => null, 'conversation' => true, 'notices' => true]);
    }

    public function setConversation(bool $on): void
    {
        $this->write(['conversation' => $on]);
    }

    public function setNotices(bool $on): void
    {
        $this->write(['notices' => $on]);
    }

    public function disconnect(): void
    {
        Setting::query()->whereIn('key', [self::KEY, self::OFFSET, self::APPROVALS])->delete();
    }

    public function offset(): int
    {
        return (int) Setting::get(self::OFFSET, 0);
    }

    public function saveOffset(int $offset): void
    {
        Setting::put(self::OFFSET, $offset);
    }

    public function approvalMessage(int $approvalId): ?int
    {
        return Setting::get(self::APPROVALS, [])[$approvalId] ?? null;
    }

    public function rememberApproval(int $approvalId, int $messageId): void
    {
        $map = Setting::get(self::APPROVALS, []);
        $map[$approvalId] = $messageId;
        Setting::put(self::APPROVALS, $map);
    }

    public function forgetApproval(int $approvalId): void
    {
        $map = Setting::get(self::APPROVALS, []);
        unset($map[$approvalId]);
        Setting::put(self::APPROVALS, $map);
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return (array) Setting::get(self::KEY, []);
    }

    /** @param  array<string, mixed>  $changes */
    private function write(array $changes): void
    {
        Setting::put(self::KEY, [...$this->read(), ...$changes]);
    }
}
