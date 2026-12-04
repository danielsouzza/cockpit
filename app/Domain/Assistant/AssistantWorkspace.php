<?php

namespace App\Domain\Assistant;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Events\AgentSessionUpdated;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Setting;
use RuntimeException;
use stdClass;

/**
 * The voice assistant is a plain `claude` session living in a
 * folder of its own (config cockpit.assistant.dir). It goes through the
 * same spawn + hooks as any project — this class only makes sure the
 * folder is set up and the hidden Project row exists:
 *
 * - CLAUDE.md: the persona (only written when missing, so local edits stay);
 * - .mcp.json: the `projects` MCP server (list/inspect/instruct projects);
 * - .claude/settings.json: MCP tools allowed, every file/shell tool
 *   denied — the assistant delegates, it never does the work itself —
 *   plus Cockpit's status hooks.
 */
class AssistantWorkspace
{
    /**
     * Tools the assistant must never use: anything that changes files or
     * runs commands — that's the projects' job, through the `projects`
     * MCP server. `mcp__cockpit` is agent-runner's per-project setup
     * server, added to every session: here it would act on the
     * assistant's own folder. Read/Glob/Grep stay allowed on purpose: a Read deny
     * rule also stops Claude Code from loading the persona (CLAUDE.md).
     */
    private const NAME_KEY = 'assistant.name';

    /** Arquivo na pasta do assistente que o hook procura (scripts/cockpit-hook.php). */
    public const MARKER = '.cockpit-assistant';

    /**
     * Versões anteriores do template (resources/assistant/CLAUDE.vN.md):
     * persona igual a uma delas, sem edição, é atualizada (ver writePersonaIn).
     */
    // Toda versão que já esteve no repositório (instalada sem edição = troca pela atual).
    private const PREVIOUS_PERSONAS = ['assistant/CLAUDE.v0.md', 'assistant/CLAUDE.v1.md', 'assistant/CLAUDE.v2.md', 'assistant/CLAUDE.v3.md', 'assistant/CLAUDE.v4.md', 'assistant/CLAUDE.v5.md'];

    public const DENIED_TOOLS = ['Bash', 'Edit', 'Write', 'MultiEdit', 'NotebookEdit', 'WebFetch', 'WebSearch', 'Task', 'mcp__cockpit'];

    public function __construct(
        private readonly ProjectOnboardingService $onboarding,
        private readonly DispatchSessionService $dispatcher,
    ) {}

    /** Nome do assistente: o de Configurações, senão o padrão do config. */
    public static function name(): string
    {
        $name = Setting::get(self::NAME_KEY);

        return is_string($name) && trim($name) !== '' ? $name : (string) config('cockpit.assistant.name');
    }

    /**
     * Troca o nome: guarda, ajusta a persona (CLAUDE.md, preservando o que
     * você editou nela) e o espaço interno. Sessão aberta só pega o nome
     * novo quando reinicia.
     */
    public function rename(string $name): void
    {
        $name = trim($name);
        $old = self::name();

        Setting::put(self::NAME_KEY, $name);

        $persona = $this->dir().'/CLAUDE.md';
        if (is_file($persona)) {
            $content = (string) file_get_contents($persona);
            // Nome com que a persona foi escrita = título "# Nome" (pode ser
            // um nome antigo, mesmo sem Setting salvo).
            $written = preg_match('/^#\s+(.+)$/m', $content, $m) ? trim($m[1]) : $old;
            $word = '/(?<![\p{L}\p{N}])'.preg_quote($written, '/').'(?![\p{L}\p{N}])/u';
            // O nome em toda parte (inclusive no que você escreveu), menos
            // quando ele é uma palavra do próprio template ("Cockpit" levaria
            // a marca [Cockpit] dos avisos; "Claude" viraria "Outro Code"):
            // aí só o título e o "Você é …".
            $template = str_replace('{{name}}', '', (string) file_get_contents(resource_path('assistant/CLAUDE.md')));
            $content = preg_match($word, $template)
                ? preg_replace(['/^#\s+'.preg_quote($written, '/').'\s*$/mu', '/Você é '.preg_quote($written, '/').'(?![\p{L}\p{N}])/u'], ["# {$name}", "Você é {$name}"], $content)
                : preg_replace($word, $name, $content);
            file_put_contents($persona, $content);
        }

        Project::query()->where('kind', Project::KIND_ASSISTANT)->update(['name' => $name]);
    }

    public function dir(): string
    {
        return rtrim((string) config('cockpit.assistant.dir'), '/');
    }

    /**
     * Idempotent: safe to call before every message.
     */
    public function ensure(): Project
    {
        $dir = $this->dir();

        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Não foi possível criar {$dir}.");
        }

        $this->writePersona($dir);
        $this->writeMcpConfig($dir);
        // Por ele o hook reconhece o terminal do assistente (passos ao vivo no dock).
        touch($dir.'/'.self::MARKER);
        $this->writeSettings($dir);
        $this->onboarding->installHooks($dir);

        $project = Project::query()->firstOrNew(['kind' => Project::KIND_ASSISTANT]);
        $project->fill([
            'name' => self::name(),
            'slug' => '_assistant',
            'path' => $dir,
        ])->save();

        return $project;
    }

    /**
     * The assistant's one "current" session — same one-row-per-folder
     * rule as SessionController::start().
     */
    public function session(): AgentSession
    {
        $project = $this->ensure();

        return $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);
    }

    /**
     * Esc no `claude` do assistente: encerra o turno em andamento. O hook
     * Stop não roda quando o usuário interrompe, então o status sai de
     * "running" aqui mesmo. false = não havia terminal pra receber.
     */
    public function interrupt(): bool
    {
        $session = $this->session();

        if (! $this->dispatcher->press($session, "\e")) {
            return false;
        }

        $session->update(['status' => AgentSession::STATUS_IDLE, 'activity' => null]);
        AgentSessionUpdated::broadcastFor($session->load('project'), hookEvent: 'Interrupt');

        return true;
    }

    /**
     * What the user said (or a [Cockpit] notice) → the assistant's terminal.
     *
     * @param  array<int, array{kind: string, mime: string, data: string}>  $attachments  imagens em base64 (só no modo chat)
     */
    public function send(string $text, array $attachments = []): bool
    {
        return $attachments === []
            ? $this->dispatcher->deliver($this->session(), $text)
            : $this->dispatcher->deliverPrompt($this->session(), $text, $attachments);
    }

    private function writePersona(string $dir): void
    {
        $this->writePersonaIn($dir);
    }

    /**
     * CLAUDE.md do assistente a partir de resources/assistant/CLAUDE.md.
     * Persona editada pelo usuário nunca é tocada. Igual a uma versão
     * anterior do template, sem edição: guarda em CLAUDE.md.bak e escreve a
     * atual — senão as ferramentas e regras novas nunca chegam a quem já
     * tinha o assistente.
     */
    public function writePersonaIn(string $dir): void
    {
        $path = $dir.'/CLAUDE.md';
        $render = fn (string $template) => str_replace('{{name}}', self::name(), (string) file_get_contents(resource_path($template)));

        if (is_file($path)) {
            $current = (string) file_get_contents($path);
            $untouchedOld = collect(self::PREVIOUS_PERSONAS)->contains(fn ($t) => $render($t) === $current);
            if (! $untouchedOld) {
                return;
            }
            file_put_contents($path.'.bak', $current);
        }

        file_put_contents($path, $render('assistant/CLAUDE.md'));
    }

    private function writeMcpConfig(string $dir): void
    {
        [$command, $args] = [config('cockpit.assistant.mcp_command')[0], array_slice(config('cockpit.assistant.mcp_command'), 1)];

        $config = ['mcpServers' => ['projects' => ['command' => $command, 'args' => $args]]];

        self::writeJson($dir.'/.mcp.json', $config);
    }

    /**
     * Merges into whatever is there (the hooks installHooks() adds stay).
     */
    private function writeSettings(string $dir): void
    {
        $claudeDir = $dir.'/.claude';

        if (! is_dir($claudeDir)) {
            mkdir($claudeDir, 0755, true);
        }

        $path = $claudeDir.'/settings.json';
        $raw = is_file($path) ? trim((string) file_get_contents($path)) : '';
        $settings = $raw === '' ? new stdClass : json_decode($raw);

        if (! $settings instanceof stdClass) {
            $settings = new stdClass;
        }

        $settings->permissions = (object) [
            'allow' => ['mcp__projects'],
            'deny' => self::DENIED_TOOLS,
        ];
        $settings->enableAllProjectMcpServers = true;
        // Ditado nativo do `claude` (Ctrl+Espaço do dock): "tap" porque o pty
        // não vê a tecla sendo solta — o dock manda um espaço pra começar e
        // outro pra parar. Só nesta pasta; os terminais seguem no "hold".
        $settings->voice = (object) ['enabled' => true, 'mode' => 'tap'];
        $settings->language ??= 'portuguese';

        self::writeJson($path, $settings);
    }

    private static function writeJson(string $path, array|stdClass $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL;

        if (! is_file($path) || file_get_contents($path) !== $json) {
            file_put_contents($path, $json);
        }
    }
}
