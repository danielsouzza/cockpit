<?php

namespace App\Domain\Assistant;

use App\Domain\Agents\Accounts\ClaudeAccounts;
use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Modelo do assistente (Configurações). null = o padrão da conta.
 *
 * A lista vem do próprio Claude Code (o init.models que o chat do
 * assistente recebe, pelo runner): família ("sonnet", "fable") com a versão
 * de hoje ("Sonnet 5.5"). Guarda-se a família: ela acompanha a versão mais
 * nova quando o Claude Code do container é atualizado, e família nova
 * aparece sozinha. A lista fica guardada (assistant.models) pra quando o
 * assistente estiver fechado; nunca vista, os apelidos de sempre.
 *
 * Vai em todo spawn do assistente (DispatchSessionService) e, com ele
 * aberto, troca na hora: no chat pelo runner (setModel); no terminal,
 * reabrindo (ocioso agora, respondendo no fim do turno).
 */
class AssistantModel
{
    public const SETTING = 'assistant.model';

    public const LIST_SETTING = 'assistant.models';

    /** Sem lista do Claude Code ainda: os apelidos que ele sempre aceita. */
    private const FALLBACK = ['sonnet' => 'Sonnet', 'opus' => 'Opus', 'haiku' => 'Haiku'];

    public function __construct(private DispatchSessionService $dispatcher, private ClaudeAccounts $accounts) {}

    /** A família salva, se ainda estiver entre as oferecidas; senão o padrão da conta. */
    public static function current(): ?string
    {
        $model = Setting::get(self::SETTING);

        return in_array($model, self::values(), true) ? $model : null;
    }

    public static function set(?string $model): void
    {
        Setting::put(self::SETTING, $model);
    }

    /** Valores que podem ser escolhidos (a lista guardada; null = padrão da conta). */
    public static function values(): array
    {
        return array_column(self::stored(), 'value');
    }

    /**
     * Opções da tela, a do Claude Code atualizada se o assistente estiver
     * aberto: [{value: null|família, label: "Sonnet 5.5", resolved: "claude-sonnet-5-5"}].
     *
     * @return array<int, array{value: ?string, label: string, resolved: ?string}>
     */
    public function options(): array
    {
        $session = $this->liveSession();
        $fresh = $session ? $this->fetch($session) : null;

        if (is_array($fresh) && ($options = self::normalize($fresh)) !== []) {
            Setting::put(self::LIST_SETTING, $options);
        }

        return self::stored();
    }

    /** Grava e, se mudou, aplica no assistente aberto. */
    public function change(?string $model): void
    {
        if ($model === self::current()) {
            return;
        }

        self::set($model);

        $session = $this->liveSession();
        if (! $session) {
            return;
        }

        $live = rescue(fn () => $this->runner()->post("/sessions/{$session->id}/model", ['model' => $model]), null, false);

        if ($live?->successful()) {
            return;
        }

        // Terminal (409) ou o runner não trocou: reabre com o modelo novo.
        if (in_array($session->status, [AgentSession::STATUS_RUNNING, AgentSession::STATUS_NEEDS_INPUT], true)) {
            $session->update(['restart_pending' => true]);

            return;
        }

        $this->dispatcher->spawn($session, restart: true);
    }

    /** A lista que o Claude Code ofereceu ao chat desta sessão, ou null. */
    private function fetch(AgentSession $session): ?array
    {
        return rescue(fn () => $this->runner()->get("/sessions/{$session->id}/models")->throw()->json('models'), null, false);
    }

    /** @return array<int, array{value: ?string, label: string, resolved: ?string}> */
    private static function stored(): array
    {
        $stored = Setting::get(self::LIST_SETTING);

        if (is_array($stored) && $stored !== []) {
            return $stored;
        }

        return [
            ['value' => null, 'label' => 'Padrão da conta', 'resolved' => null],
            ...array_map(fn ($value, $label) => ['value' => $value, 'label' => $label, 'resolved' => null], array_keys(self::FALLBACK), self::FALLBACK),
        ];
    }

    /**
     * init.models → opções. "default" vira o padrão da conta, com a versão
     * que a descrição traz ("Opus 5.5 · …"). Item torto fica de fora.
     *
     * @param  array<int, mixed>  $models
     * @return array<int, array{value: ?string, label: string, resolved: ?string}>
     */
    private static function normalize(array $models): array
    {
        $default = ['value' => null, 'label' => 'Padrão da conta', 'resolved' => null];
        $options = [];

        foreach ($models as $m) {
            if (! is_array($m) || ! is_string($m['value'] ?? null) || $m['value'] === '') {
                continue;
            }

            $resolved = $m['resolvedModel'] ?? null;

            // Versão antiga fixa ("claude-sonnet-4-6"): o valor é a própria
            // versão. A escolha aqui é por família, que acompanha a mais nova.
            if ($m['value'] === $resolved) {
                continue;
            }

            if ($m['value'] === 'default') {
                $today = trim(explode('·', (string) ($m['description'] ?? ''))[0]);
                $default = ['value' => null, 'label' => $today !== '' ? "Padrão da conta (hoje {$today})" : 'Padrão da conta', 'resolved' => $resolved];

                continue;
            }

            $options[] = ['value' => $m['value'], 'label' => (string) ($m['displayName'] ?? $m['value']), 'resolved' => $resolved];
        }

        return $options === [] ? [] : [$default, ...$options];
    }

    private function liveSession(): ?AgentSession
    {
        try {
            $session = Project::query()->where('kind', Project::KIND_ASSISTANT)->first()?->agentSessions()->latest('id')->first();
        } catch (Throwable) {
            return null;
        }

        return $session && in_array((string) $session->id, $this->accounts->liveSessions(), true) ? $session : null;
    }

    private function runner(): PendingRequest
    {
        return Http::withToken(config('cockpit.hook_token'))->baseUrl(config('cockpit.agent_runner_url'))->connectTimeout(2)->timeout(5);
    }
}
