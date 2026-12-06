<?php

namespace App\Domain\Assistant;

use App\Models\Project;
use Illuminate\Support\Str;

/**
 * Um passo do assistente (ferramenta + entrada, vindos do hook PreToolUse)
 * em português, pro dock: "Mandando instrução pro TechRios", com o texto
 * da instrução como detalhe.
 */
class AssistantSteps
{
    private const DETAIL_MAX = 500;

    // "Subindo os…" / sem ação conhecida, "Mexendo nos…".
    private const CONTAINER_ACTIONS = ['up' => 'Subindo ', 'stop' => 'Parando ', 'recreate' => 'Recriando '];

    /**
     * @param  array<string, mixed>  $input
     * @return array{label: string, detail: ?string}
     */
    public function describe(string $tool, array $input): array
    {
        if (str_starts_with($tool, 'mcp__projects__')) {
            return $this->orchestrator(substr($tool, strlen('mcp__projects__')), $input);
        }

        $text = fn (string ...$keys) => collect($keys)->map(fn ($k) => $input[$k] ?? null)->first(fn ($v) => is_string($v) && $v !== '');

        [$label, $detail] = match ($tool) {
            'Read', 'Glob' => ['Lendo o código', $text('file_path', 'pattern')],
            'Grep' => ['Buscando no código', $text('pattern')],
            'Edit', 'MultiEdit', 'NotebookEdit', 'Write' => ['Editando', $text('file_path', 'notebook_path')],
            'Bash' => ['Rodando comando', $text('command')],
            'WebFetch', 'WebSearch' => ['Pesquisando', $text('url', 'query')],
            'Task', 'Agent' => ['Com subagente', $text('description')],
            'TodoWrite' => ['Planejando', null],
            default => [str_starts_with($tool, 'mcp__') ? $this->mcpName($tool) : 'Trabalhando', null],
        };

        return ['label' => $label, 'detail' => $this->clip($detail)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{label: string, detail: ?string}
     */
    private function orchestrator(string $name, array $input): array
    {
        $project = $this->projectName($input['project'] ?? null);

        [$label, $detail] = match ($name) {
            'list_projects' => ['Vendo os projetos', null],
            'get_project' => ["Lendo o {$project}", null],
            'send_instruction' => ["Mandando instrução pro {$project}", $input['instruction'] ?? null],
            'get_task' => ['Lendo a resposta da tarefa #'.($input['task'] ?? '?'), null],
            'ver_terminal' => ["Olhando o terminal do {$project}", null],
            'teclar' => ["Teclando no {$project}", implode(', ', array_filter((array) ($input['keys'] ?? []), 'is_string'))],
            'reiniciar' => ["Reiniciando o {$project}", null],
            'containers' => [(self::CONTAINER_ACTIONS[$input['acao'] ?? ''] ?? 'Mexendo n')."os containers do {$project}", null],
            'logs' => ["Lendo os logs do {$project}", null],
            'abrir_pr' => ["Abrindo PR do {$project}", $input['titulo'] ?? null],
            'trocar_conta' => ["Trocando a conta do {$project}", isset($input['tipo'], $input['conta']) ? "{$input['tipo']}: {$input['conta']}" : null],
            'frente' => [($input['acao'] ?? '') === 'encerrar' ? "Encerrando a frente {$project}" : "Criando frente no {$project}", $input['nome'] ?? null],
            'chat' => [match ($input['acao'] ?? '') {
                'fechar' => "Fechando o chat do {$project}",
                'trocar' => "Trocando a conversa do {$project}",
                default => "Vendo as conversas do {$project}",
            }, null],
            default => [$this->mcpName("mcp__projects__{$name}"), null],
        };

        return ['label' => $label, 'detail' => $this->clip(is_string($detail) && $detail !== '' ? $detail : null)];
    }

    /** O MCP aceita id ou nome; mostra sempre o nome cadastrado. */
    private function projectName(mixed $ref): string
    {
        $ref = trim((string) (is_scalar($ref) ? $ref : ''));

        if ($ref === '') {
            return 'projeto';
        }

        $project = ctype_digit($ref)
            ? Project::query()->find((int) $ref)
            : Project::query()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->orWhere('slug', Str::slug($ref))->first();

        return $project?->name ?? (ctype_digit($ref) ? "projeto {$ref}" : $ref);
    }

    /** mcp__github__create_issue → "Usando github · create issue" (igual ao hook). */
    private function mcpName(string $tool): string
    {
        $parts = explode('__', $tool, 3);
        $name = str_replace('_', ' ', $parts[2] ?? '');

        return 'Usando '.($parts[1] ?? '').($name !== '' ? " · {$name}" : '');
    }

    private function clip(?string $text): ?string
    {
        $text = $text === null ? null : trim($text);

        if ($text === null || $text === '') {
            return null;
        }

        return mb_strlen($text) > self::DETAIL_MAX ? mb_substr($text, 0, self::DETAIL_MAX).'…' : $text;
    }
}
