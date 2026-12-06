<?php

namespace App\Domain\Agents\Services;

use App\Domain\Assistant\AssistantCrons;
use App\Domain\Assistant\AssistantModel;
use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Events\AgentSessionUpdated;
use App\Jobs\FlushAssistantNotices;
use App\Models\AgentSession;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Creates agent_sessions rows and asks agent-runner to spawn (or ensure
 * the existence of) a real `claude` terminal process for them. Once
 * spawned, all actual interaction happens over a WebSocket straight
 * between the browser and agent-runner — this class is only ever
 * involved at "make sure a process exists", never in the conversation
 * itself. See agent-runner/README.md.
 */
class DispatchSessionService
{
    public function __construct(private ProjectOnboardingService $onboarding) {}

    /**
     * Idempotent from the caller's point of view: agent-runner itself
     * decides whether this is a fresh spawn, a "already running, no-op"
     * (opening the WS is enough), or a `--resume` respawn after the
     * process died — see PtyRegistry.spawn() in agent-runner.
     *
     * $initialPrompt: vira o 1º prompt do `claude` (argumento da CLI). Se
     * o processo já estava vivo, é digitado no terminal dele.
     * $restart: encerra o `claude` vivo desta sessão e sobe de novo com
     * --resume — é como a conta do Claude do projeto é trocada.
     */
    public function spawn(AgentSession $agentSession, ?string $initialPrompt = null, bool $restart = false): AgentSession
    {
        $this->ensureSpawned($agentSession, $initialPrompt, restart: $restart);

        return $agentSession;
    }

    /**
     * Same as spawn(), but tells the caller what agent-runner did:
     * "spawned" (fresh process), "already_running", or null when it
     * couldn't be reached / refused.
     *
     * $trustFolder: pre-accept Claude Code's "trust this folder?" dialog.
     * Only for spawns nobody is watching (the voice assistant) — typed
     * input would otherwise land in that dialog and exit `claude`.
     */
    public function ensureSpawned(AgentSession $agentSession, ?string $initialPrompt = null, bool $trustFolder = false, bool $restart = false, ?string $permissionMode = null): ?string
    {
        $agentSession->load('project');
        $account = $agentSession->project->claudeAccount();
        $status = null;
        $token = config('cockpit.hook_token');

        // Sem hook = sem status no Cockpit. Garante antes de subir o
        // `claude` (que lê os hooks só na inicialização) — cobre
        // instâncias criadas antes disso e hook apagado à mão.
        try {
            $this->onboarding->installHooks($agentSession->project->path);
        } catch (Throwable $e) {
            Log::warning('Could not ensure Cockpit hooks before spawn.', ['path' => $agentSession->project->path, 'error' => $e->getMessage()]);
        }

        try {
            $response = Http::withToken($token)
                ->timeout(20) // troca de conta espera o `claude` antigo sair
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/spawn", [
                    'project_path' => $agentSession->project->path,
                    'resume_session_id' => $agentSession->claude_session_id,
                    // $permissionMode: só este processo (modo plano/auto das tarefas do assistente).
                    'permission_mode' => $permissionMode ?? $agentSession->permission_mode,
                    // Tamanho da conversa: quando o Claude Code compacta (config cockpit.context).
                    'context' => config('cockpit.context.'.($agentSession->project->isAssistant() ? 'assistant' : 'project')),
                    // Modelo do assistente (Configurações); projetos: o padrão da conta.
                    'model' => $agentSession->project->isAssistant() ? AssistantModel::current() : null,
                    'initial_prompt' => $initialPrompt,
                    'trust_folder' => $trustFolder,
                    // Conta do Claude do projeto (fixa ou a principal).
                    'account' => $account->slug,
                    // GH_TOKEN da sessão: conta do GitHub do projeto (fixa
                    // ou a padrão); null = sem GitHub conectado.
                    'github_token' => $agentSession->project->githubAccount()?->credentials,
                    'restart' => $restart,
                ]);

            $data = $response->successful() ? $response->json() : null;

            if ($response->successful()) {
                $agentSession->update(['claude_account_id' => $account->id]);
            }

            // Já vivo: digita (texto e Enter separados — junto vira colagem).
            if ($initialPrompt && ($data['status'] ?? null) === 'already_running') {
                $this->type($agentSession, $initialPrompt);
            }

            if ($data && ($data['transcript_path'] ?? null)) {
                $agentSession->update(['transcript_path' => $data['transcript_path']]);
            }

            $status = $data['status'] ?? null;

            if (! $response->successful()) {
                Log::warning('agent-runner refused to spawn.', ['status' => $response->status(), 'body' => $response->body()]);
            }
        } catch (Throwable $e) {
            Log::error('Failed to reach agent-runner.', ['error' => $e->getMessage()]);
        }

        AgentSessionUpdated::broadcastFor($agentSession->fresh('project'));

        // Assistente aberto: entrega os avisos guardados enquanto esteve fechado.
        if ($agentSession->project->isAssistant()) {
            FlushAssistantNotices::schedule();
        }

        // Processo novo do assistente: os crons do anterior morreram com ele.
        if ($status === 'spawned' && $agentSession->project->isAssistant()) {
            AssistantCrons::clear();
        }

        return $status;
    }

    /**
     * Makes sure the session's terminal is up, then types $text into it
     * and submits — used by the voice assistant, both to talk to its own
     * session and to hand instructions to a project. A fresh process
     * gets the same pause spawnWithPrompt() uses.
     *
     * $restart + $permissionMode: reabre o `claude` (--resume) naquele modo
     * antes de digitar — o modo plano das tarefas do assistente.
     */
    public function deliver(AgentSession $agentSession, string $text, bool $restart = false, ?string $permissionMode = null): bool
    {
        // Chat: a mensagem vai inteira numa chamada só. Digitada (texto e
        // Enter em duas escritas), duas mensagens simultâneas — um canal e
        // um aviso, de processos diferentes — se misturavam num prompt só.
        // Terminal (o runner diz ok:false pro prompt): digita, um por vez.
        return $this->retrying($agentSession, fn () => $this->prompt($agentSession, $text, []) || $this->typeInTurn($agentSession, $text), $restart, $permissionMode);
    }

    /** Digita no terminal com a vez dele: texto e Enter de mensagens diferentes não se intercalam. */
    private function typeInTurn(AgentSession $agentSession, string $text): bool
    {
        return (bool) Cache::lock("session-input.{$agentSession->id}", 15)->block(10, fn () => $this->type($agentSession, $text));
    }

    /**
     * Interrompe o turno em andamento (no chat, a interrupção do SDK; no
     * terminal, Esc). false = não havia processo ou o runner não respondeu.
     */
    public function interrupt(AgentSession $agentSession): bool
    {
        try {
            return (bool) Http::withToken(config('cockpit.hook_token'))
                ->timeout(10)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/interrupt")
                ->throw()
                ->json('ok');
        } catch (Throwable $e) {
            Log::warning('Failed to interrupt a session.', ['agent_session_id' => $agentSession->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Fecha o `claude` da sessão (terminal ou chat) sem reabrir; o runner
     * avisa a saída (exited) e a linha volta a ociosa. true = estava aberto,
     * false = já estava fechado, null = o runner não respondeu.
     */
    public function stop(AgentSession $agentSession): ?bool
    {
        try {
            return (bool) Http::withToken(config('cockpit.hook_token'))
                ->timeout(20)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/stop")
                ->throw()
                ->json('was_live');
        } catch (Throwable $e) {
            Log::warning('Failed to stop a session.', ['agent_session_id' => $agentSession->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Como deliver(), com anexos (imagem que chegou por um canal). Só a
     * sessão em modo chat recebe anexo: vai inteiro, numa mensagem só.
     *
     * @param  array<int, array{kind: string, mime: string, data: string}>  $attachments  data em base64
     */
    public function deliverPrompt(AgentSession $agentSession, string $text, array $attachments): bool
    {
        return $this->retrying($agentSession, fn () => $this->prompt($agentSession, $text, $attachments));
    }

    /**
     * Duas tentativas: o processo pode morrer entre "já está aberto" e a
     * escrita (agent-runner reiniciado, `claude` saiu) — aí a mensagem
     * cairia no vazio. Na segunda, ensureSpawned abre de novo.
     *
     * @param  Closure(): bool  $write
     */
    private function retrying(AgentSession $agentSession, Closure $write, bool $restart = false, ?string $permissionMode = null): bool
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            // Só a 1ª tentativa reabre; na 2ª o processo já é o novo.
            $status = $this->ensureSpawned($agentSession, trustFolder: true, restart: $restart && $attempt === 0, permissionMode: $permissionMode);

            if ($status === null) {
                return false;
            }

            if ($status === 'spawned') {
                Sleep::for(2)->seconds();
            }

            if ($write()) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, array{kind: string, mime: string, data: string}>  $attachments */
    private function prompt(AgentSession $agentSession, string $text, array $attachments): bool
    {
        try {
            return (bool) Http::withToken(config('cockpit.hook_token'))
                ->timeout(30)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/prompt", ['text' => $text, 'attachments' => $attachments])
                ->throw()
                ->json('ok', false);
        } catch (Throwable $e) {
            Log::error('Failed to send prompt with attachments.', ['agent_session_id' => $agentSession->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Text and Enter go as two writes: `claude` treats a burst of input
     * as a paste, and a newline inside a paste is a line break, not
     * "send". false = no process got it (agent-runner answered ok:false)
     * or agent-runner couldn't be reached.
     */
    public function type(AgentSession $agentSession, string $text): bool
    {
        try {
            $wrote = $this->input($agentSession, $text);
            Sleep::for(150)->milliseconds();

            return $this->input($agentSession, "\r") && $wrote;
        } catch (Throwable $e) {
            Log::error('Failed to type into terminal.', ['agent_session_id' => $agentSession->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Uma tecla crua (ex.: Esc = "\e"), sem Enter. false = nenhum processo
     * recebeu (agent-runner respondeu ok:false) ou ele não respondeu.
     */
    public function press(AgentSession $agentSession, string $data): bool
    {
        try {
            return (bool) Http::withToken(config('cockpit.hook_token'))
                ->timeout(10)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/input", ['data' => $data])
                ->throw()
                ->json('ok', true);
        } catch (Throwable $e) {
            Log::warning('Failed to press a key in terminal.', ['agent_session_id' => $agentSession->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** true = havia processo pra receber (agent-runner antigo sempre dizia ok). */
    private function input(AgentSession $agentSession, string $data): bool
    {
        return (bool) Http::withToken(config('cockpit.hook_token'))
            ->timeout(10)
            ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/input", ['data' => $data])
            ->throw()
            ->json('ok', true);
    }

    /**
     * Fase 4: work-item drag-drop. Spawns like normal, then types the
     * prompt into the freshly-spawned pty itself — no browser involved
     * at this point, the card was dropped on the dashboard, not typed
     * into an open terminal. A brief pause first: `claude`'s own TUI
     * needs a moment to attach its input handler after the process
     * starts — sending immediately risked the prompt arriving before
     * anything was listening (confirmed empirically, not theoretical).
     */
    public function spawnWithPrompt(AgentSession $agentSession, string $prompt): AgentSession
    {
        $this->spawn($agentSession);

        sleep(2);

        $token = config('cockpit.hook_token');

        try {
            Http::withToken($token)
                ->timeout(10)
                ->post(config('cockpit.agent_runner_url')."/sessions/{$agentSession->id}/input", [
                    'data' => $prompt."\n",
                ]);
        } catch (Throwable $e) {
            Log::error('Failed to type initial prompt into terminal.', ['error' => $e->getMessage()]);
        }

        return $agentSession;
    }
}
