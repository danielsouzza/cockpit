<?php

namespace App\Http\Controllers;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Assistant\AssistantCrons;
use App\Domain\Assistant\AssistantWorkspace;
use App\Domain\Assistant\ProjectNotices;
use App\Domain\Assistant\VoiceSettings;
use App\Events\AgentSessionUpdated;
use App\Jobs\FlushAssistantNotices;
use App\Models\AssistantTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Browser side of the voice assistant (resources/js/assistant): boot its
 * terminal, hand it what the user said, and turn its replies into audio.
 */
class VoiceAssistantController extends Controller
{
    public function __construct(
        private readonly AssistantWorkspace $assistant,
        private readonly DispatchSessionService $dispatcher,
    ) {}

    /**
     * Makes sure the assistant's terminal is running; returns where the
     * dock connects to watch it.
     */
    public function start(): JsonResponse
    {
        try {
            $session = $this->assistant->session();
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }

        // Folder Cockpit itself created — no reason to ask about trusting it.
        $status = $this->dispatcher->ensureSpawned($session, trustFolder: true);

        if ($status === null) {
            return response()->json(['message' => 'agent-runner fora do ar — não deu pra abrir o assistente.'], 502);
        }

        return response()->json([
            'agent_session_id' => $session->id,
            // Chat (agent-runner chatRegistry) — o mesmo componente dos projetos.
            'ws_url' => config('cockpit.agent_runner_ws_url')."/ws/chat/{$session->id}?token=".config('cockpit.hook_token'),
            'spawned' => $status === 'spawned',
            // Ditado pelo reconhecimento do Claude (agent-runner dictate.mjs):
            // microfone do navegador, texto parcial ao vivo.
            'dictate_url' => config('cockpit.agent_runner_ws_url')."/ws/dictate/{$session->id}?token=".config('cockpit.hook_token'),
        ]);
    }

    public function message(Request $request): JsonResponse
    {
        $text = $this->text($request, 5000);

        if ($text === null) {
            return response()->json(['message' => 'Texto vazio.'], 422);
        }

        if (! $this->assistant->send($text)) {
            return response()->json(['message' => 'Não consegui falar com o assistente (agent-runner fora do ar?).'], 502);
        }

        return response()->json(['ok' => true]);
    }

    /** Esc no terminal do assistente: para o que ele estiver fazendo. */
    /** Sino do dock: avisos dos projetos pro assistente (ProjectNotices). */
    public function notices(Request $request): JsonResponse
    {
        ProjectNotices::setEnabled($request->validate(['on' => ['required', 'boolean']])['on']);

        return response()->json(['on' => ProjectNotices::enabled()]);
    }

    public function interrupt(): JsonResponse
    {
        try {
            return response()->json(['interrupted' => $this->assistant->interrupt()]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    /**
     * Tarefas que o assistente mandou e ainda não voltaram, com o que o
     * projeto está fazendo agora — a faixa "Em andamento" do dock.
     */
    /**
     * Estado real da sessão do assistente, no formato do broadcast: o dock
     * confere ao abrir, ao voltar pra aba e ao reconectar (evento perdido
     * deixava o turno em "Pensando…").
     */
    public function state(): JsonResponse
    {
        $session = $this->assistant->session()->load('project');

        return response()->json((new AgentSessionUpdated($session, $session->last_message))->broadcastWith());
    }

    /**
     * Parar um agendamento do assistente: o cron vive no processo dele, então
     * quem apaga é ele (CronDelete). O dock mostra "parando" até o hook
     * relatar que apagou.
     */
    public function stopCron(string $id): JsonResponse
    {
        $cron = AssistantCrons::stopping($id);
        abort_unless($cron !== null, 404);

        FlushAssistantNotices::add("[Cockpit] O usuário pediu pra parar o agendamento {$id} (".($cron['human'] ?? $cron['cron'])."): apague com CronDelete {$id} e confirme em uma frase.");

        return response()->json(['crons' => self::crons()]);
    }

    /** @return array<int, array<string, mixed>> agendados do assistente, pro dock */
    private static function crons(): array
    {
        return array_map(fn (array $c) => [
            'id' => $c['id'],
            'human' => $c['human'] ?? $c['cron'],
            'prompt' => mb_substr($c['prompt'], 0, 300),
            'recurring' => $c['recurring'],
            'fired' => $c['fired'],
            'last_fired_at' => $c['last_fired_at'],
            'stopping' => $c['stopping'],
        ], AssistantCrons::active());
    }

    public function tasks(): JsonResponse
    {
        // Diretas pendentes e as de plano em qualquer etapa (na fila, planejando, aprovadas, executando).
        $tasks = AssistantTask::query()
            ->whereIn('status', [AssistantTask::STATUS_PENDING, AssistantTask::STATUS_QUEUED, AssistantTask::STATUS_PLANNING, AssistantTask::STATUS_APPROVED, AssistantTask::STATUS_EXECUTING])
            ->with(['project' => fn ($q) => $q->with(['agentSessions' => fn ($s) => $s->latest('id')->limit(1)])])
            ->oldest('id')
            ->get();

        return response()->json(['crons' => self::crons(), 'tasks' => $tasks->map(function (AssistantTask $task) {
            $session = $task->project?->agentSessions->first();

            return [
                'id' => $task->id,
                'mode' => $task->mode,
                'task_status' => $task->status,
                'instruction' => mb_substr($task->instruction, 0, 300),
                'created_at' => $task->created_at,
                'project' => $task->project ? ['id' => $task->project->id, 'name' => $task->project->name, 'slug' => $task->project->slug] : null,
                'status' => $session?->status,
                'activity' => $session?->activity,
            ];
        })->values()]);
    }

    /**
     * MP3 do provedor escolhido em Configurações; 204 = o navegador fala.
     * `provider`/`voice` opcionais: "Ouvir" da tela de configurações antes
     * de salvar.
     */
    public function speech(Request $request, VoiceSettings $voice): Response|JsonResponse
    {
        $text = $this->text($request, 2000);

        if ($text === null) {
            return response()->json(['message' => 'Texto vazio.'], 422);
        }

        $provider = in_array($request->input('provider'), VoiceSettings::PROVIDERS, true) ? $request->input('provider') : null;
        $voiceId = is_string($request->input('voice')) ? mb_substr($request->input('voice'), 0, 120) : null;

        try {
            $audio = $voice->synthesize($text, $provider, $voiceId);
        } catch (Throwable $e) {
            Log::warning('Voice synthesis failed, falling back to browser voice.', ['error' => $e->getMessage()]);

            return response()->noContent();
        }

        if ($audio === null) {
            return response()->noContent();
        }

        return response($audio, 200, ['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'no-store']);
    }

    /**
     * Called with fetch(), so a bad request answers JSON instead of the
     * web routes' redirect-back-with-errors.
     */
    private function text(Request $request, int $max): ?string
    {
        $text = $request->input('text');

        return is_string($text) && trim($text) !== '' ? mb_substr(trim($text), 0, $max) : null;
    }
}
