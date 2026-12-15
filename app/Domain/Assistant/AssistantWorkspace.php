<?php

namespace App\Domain\Assistant;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Domain\Projects\Services\ProjectOnboardingService;
use App\Events\AgentSessionUpdated;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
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
    private const PREVIOUS_PERSONAS = ['assistant/CLAUDE.v0.md', 'assistant/CLAUDE.v1.md', 'assistant/CLAUDE.v2.md', 'assistant/CLAUDE.v3.md', 'assistant/CLAUDE.v4.md', 'assistant/CLAUDE.v5.md', 'assistant/CLAUDE.v6.md'];

    // Agent/Task: subagente (o nome mudou; os dois). Cron fica liberado: o
    // Cockpit acompanha cada um (AssistantCrons) e o hook recusa o recorrente
    // de menos de 10 min (em 02/12 ele criou 14 de 4 em 4 min pra conferir tarefas).
    public const DENIED_TOOLS = ['Bash', 'Edit', 'Write', 'MultiEdit', 'NotebookEdit', 'WebFetch', 'WebSearch', 'Agent', 'Task', 'mcp__cockpit'];

    /**
     * Sempre pedem aprovação, mesmo com `mcp__projects` liberado (ask
     * vence allow): um MCP local roda programa na máquina.
     */
    public const ASK_TOOLS = ['mcp__projects__adicionar_mcp', 'mcp__projects__remover_mcp'];

    /** Servidor que o Cockpit gerencia: não se adiciona nem remove por fora. */
    public const OWN_SERVER = 'projects';

    /** Cache: MCP mudou, reiniciar o assistente no fim do turno. */
    public const RELOAD_KEY = 'assistant.mcp_reload';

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
     * Encerra o turno em andamento do assistente (no chat, a interrupção do
     * SDK; um Esc no buffer de texto não interrompia nada e grudava na
     * próxima mensagem). O hook Stop não roda quando o turno é interrompido,
     * então o status sai de "running" aqui mesmo. false = sem processo.
     */
    public function interrupt(): bool
    {
        $session = $this->session();

        if (! $this->dispatcher->interrupt($session)) {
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

    public function prepareOpenCodeChat(): void
    {
        $this->ensure();
        $file = $this->dir().'/opencode.json';
        $config = is_file($file) ? json_decode((string) file_get_contents($file)) : new stdClass;
        if (! $config instanceof stdClass) {
            throw new RuntimeException('O arquivo opencode.json do assistente é inválido.');
        }

        $config->mcp ??= new stdClass;
        $config->mcp->projects = (object) [
            'type' => 'local',
            'command' => config('cockpit.assistant.mcp_command'),
            'enabled' => true,
            'environment' => ['COCKPIT_ASSISTANT_MCP_FIXED' => '1'],
        ];
        $config->instructions = array_values(array_unique([...(array) ($config->instructions ?? []), 'CLAUDE.md']));
        $config->permission = (object) ['*' => 'deny', 'projects_*' => 'allow'];
        self::writeJson($file, $config);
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

    /** Servidores do .mcp.json além do `projects`: nome => config. */
    public function mcpServers(): array
    {
        $raw = is_file($this->dir().'/.mcp.json') ? json_decode((string) file_get_contents($this->dir().'/.mcp.json'), true) : null;

        return collect(is_array($raw['mcpServers'] ?? null) ? $raw['mcpServers'] : [])
            ->except(self::OWN_SERVER)
            ->all();
    }

    /**
     * Grava (ou troca) um servidor e libera as ferramentas dele. Entra
     * quando o assistente reiniciar — ver RELOAD_KEY.
     */
    public function addMcpServer(string $name, array $config): void
    {
        $this->ensure();
        $this->editJson($this->dir().'/.mcp.json', function (stdClass $c) use ($name, $config) {
            $c->mcpServers->{$name} = json_decode(json_encode((object) $config));
        });
        $this->editJson($this->dir().'/.claude/settings.json', function (stdClass $s) use ($name) {
            $s->permissions->allow = array_values(array_unique([...$s->permissions->allow, "mcp__{$name}"]));
        });
        Cache::forever(self::RELOAD_KEY, true);
    }

    /** false = não existia. */
    public function removeMcpServer(string $name): bool
    {
        if (! array_key_exists($name, $this->mcpServers())) {
            return false;
        }

        $this->editJson($this->dir().'/.mcp.json', function (stdClass $c) use ($name) {
            unset($c->mcpServers->{$name});
        });
        $this->editJson($this->dir().'/.claude/settings.json', function (stdClass $s) use ($name) {
            $s->permissions->allow = array_values(array_diff($s->permissions->allow, ["mcp__{$name}"]));
        });
        Cache::forever(self::RELOAD_KEY, true);

        return true;
    }

    private function editJson(string $path, callable $edit): void
    {
        $data = json_decode((string) file_get_contents($path));
        $edit($data);
        self::writeJson($path, $data);
    }

    /**
     * Garante o servidor `projects`; outros que você adicionou no
     * .mcp.json (ClickUp etc.) ficam.
     */
    private function writeMcpConfig(string $dir): void
    {
        [$command, $args] = [config('cockpit.assistant.mcp_command')[0], array_slice(config('cockpit.assistant.mcp_command'), 1)];

        $path = $dir.'/.mcp.json';
        $raw = is_file($path) ? trim((string) file_get_contents($path)) : '';
        $config = $raw === '' ? new stdClass : json_decode($raw);

        if (! $config instanceof stdClass) {
            $config = new stdClass;
        }

        if (! ($config->mcpServers ?? null) instanceof stdClass) {
            $config->mcpServers = new stdClass;
        }

        $config->mcpServers->projects = (object) ['command' => $command, 'args' => $args];

        self::writeJson($path, $config);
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

        // `mcp__projects` e os bloqueios sempre; o que você liberou a mais
        // (ex.: mcp__clickup) fica. Deny vence allow, então nada daqui
        // reabre ferramenta de arquivo/shell.
        $permissions = ($settings->permissions ?? null) instanceof stdClass ? $settings->permissions : new stdClass;
        $list = fn (string $key) => array_values(array_filter((array) ($permissions->{$key} ?? []), 'is_string'));

        $permissions->allow = array_values(array_unique(['mcp__projects', ...$list('allow')]));
        $permissions->deny = array_values(array_unique([...self::DENIED_TOOLS, ...$list('deny')]));
        $permissions->ask = array_values(array_unique([...self::ASK_TOOLS, ...$list('ask')]));
        $settings->permissions = $permissions;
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
