<?php

namespace App\Domain\Assistant\Telegram;

use App\Domain\Agents\Approvals;
use App\Domain\Assistant\AssistantTasks;
use App\Models\Approval;
use Illuminate\Support\Str;

/**
 * Um pedido dos agentes (Approval) como mensagem do Telegram: o texto, os
 * botões, o que cada botão responde (no formato de Approvals::answer) e a
 * linha final quando o pedido se resolve. Os dois lados ficam aqui pra o
 * callback_data e a resposta nunca se desencontrarem.
 *
 * callback_data: "ap:<id>:allow", "ap:<id>:deny", "ap:<id>:always:<n>"
 * (sugestão n do Claude) e "ap:<id>:opt:<n>" (opção n da pergunta).
 */
final class TelegramApprovalMessage
{
    private const MAX_TEXT = 3500;

    private function __construct(private readonly Approval $approval) {}

    public static function for(Approval $approval): self
    {
        $approval->loadMissing('project');

        return new self($approval);
    }

    public function text(): string
    {
        $project = $this->approval->project?->name ?? 'projeto';
        $input = $this->approval->payload['tool_input'] ?? [];

        $body = match ($this->approval->kind) {
            'permission' => "🔐 {$project} pede permissão: {$this->approval->tool_name}\n\n".$this->toolSummary($input),
            'plan' => "📋 {$project} propõe um plano:\n\n".($input['plan'] ?? ''),
            'question' => "❓ {$project} pergunta:\n\n".$this->questionsText($input['questions'] ?? []),
            default => "{$project}: {$this->approval->tool_name}",
        };

        return Str::limit(trim($body), self::MAX_TEXT, '…');
    }

    /** @return array<int, array<int, array{0: string, 1: string}>> */
    public function buttons(): array
    {
        $id = $this->approval->id;

        return match ($this->approval->kind) {
            'permission' => array_values(array_filter([
                [['✅ Permitir', "ap:{$id}:allow"], ['❌ Negar', "ap:{$id}:deny"]],
                ...array_map(
                    fn (int $i) => [[Str::limit($this->suggestionLabel($this->suggestions()[$i]), 60), "ap:{$id}:always:{$i}"]],
                    array_keys($this->suggestions()),
                ),
            ])),
            'plan' => [[[$this->planTask() ? '✅ Aprovar e executar' : '✅ Aprovar plano', "ap:{$id}:allow"], ['❌ Rejeitar', "ap:{$id}:deny"]]],
            'question' => $this->answerableQuestion() === null ? [] : array_map(
                fn (int $i, array $option) => [[Str::limit((string) ($option['label'] ?? ''), 60), "ap:{$id}:opt:{$i}"]],
                array_keys($this->answerableQuestion()['options']),
                $this->answerableQuestion()['options'],
            ),
            default => [],
        };
    }

    /**
     * O botão apertado → resposta pro Approvals::answer; null = botão que
     * não é deste pedido.
     *
     * @return array<string, mixed>|null
     */
    public function answerFor(string $action): ?array
    {
        $parts = explode(':', $action);

        return match (true) {
            $parts === ['allow'] && $this->approval->kind !== 'question' => ['decision' => 'allow'],
            $parts === ['deny'] && $this->approval->kind !== 'question' => ['decision' => 'deny', 'message' => 'O usuário negou pelo Telegram.'],
            $parts[0] === 'always' && $this->approval->kind === 'permission' && isset($this->suggestions()[(int) ($parts[1] ?? -1)]) => ['decision' => 'allow', 'suggestion' => (int) $parts[1]],
            $parts[0] === 'opt' && ($question = $this->answerableQuestion()) && isset($question['options'][(int) ($parts[1] ?? -1)]) => [
                'decision' => 'allow',
                'answers' => [$question['question'] => (string) $question['options'][(int) $parts[1]]['label']],
            ],
            default => null,
        };
    }

    /** O texto do pedido com o desfecho no fim, sem botões. */
    public function closedText(): string
    {
        return $this->text()."\n\n".$this->outcome();
    }

    public function outcome(): string
    {
        $output = $this->approval->hook_output;

        return match (true) {
            $this->approval->status === Approval::EXPIRED => '⏱ Expirou: responda no terminal.',
            $this->approval->status === Approval::CANCELLED => '↩ Resolvido em outro lugar.',
            $output === null => '↩ Respondido no terminal.',
            $this->approval->kind === 'permission' => match ($output['hookSpecificOutput']['decision']['behavior'] ?? null) {
                'allow' => isset($output['hookSpecificOutput']['decision']['updatedPermissions']) ? '✅ Permitido sempre' : '✅ Permitido',
                default => '❌ Negado',
            },
            $this->approval->kind === 'question' => '✅ Respondido: '.implode(', ', $output['hookSpecificOutput']['updatedInput']['answers'] ?? []),
            ($output['hookSpecificOutput']['permissionDecision'] ?? null) === 'allow',
            in_array($output['hookSpecificOutput']['permissionDecisionReason'] ?? null, [AssistantTasks::APPROVED_REASON, Approvals::PLAN_APPROVED_REASON], true) => '✅ Plano aprovado',
            default => '❌ Plano rejeitado',
        };
    }

    /** @param  array<string, mixed>  $input */
    private function toolSummary(array $input): string
    {
        return match ($this->approval->tool_name) {
            'Bash' => trim(($input['description'] ?? '')."\n$ ".($input['command'] ?? '')),
            'Edit', 'MultiEdit', 'Write', 'NotebookEdit' => (string) ($input['file_path'] ?? $input['notebook_path'] ?? ''),
            'WebFetch' => (string) ($input['url'] ?? ''),
            default => json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '',
        };
    }

    /** @param  array<int, array<string, mixed>>  $questions */
    private function questionsText(array $questions): string
    {
        $text = implode("\n\n", array_map(function (array $q) {
            $options = implode("\n", array_map(fn ($o) => '• '.($o['label'] ?? '').(! empty($o['description']) ? " — {$o['description']}" : ''), $q['options'] ?? []));

            return trim(($q['question'] ?? '')."\n".$options);
        }, $questions));

        return $this->answerableQuestion() === null ? "{$text}\n\nResponda no Cockpit." : $text;
    }

    /**
     * Só uma pergunta de escolha única cabe em botões; várias perguntas ou
     * múltipla escolha ficam pro Cockpit.
     *
     * @return array{question: string, options: array<int, array<string, mixed>>}|null
     */
    private function answerableQuestion(): ?array
    {
        $questions = $this->approval->payload['tool_input']['questions'] ?? [];

        if (count($questions) !== 1 || ! empty($questions[0]['multiSelect']) || empty($questions[0]['options'])) {
            return null;
        }

        return ['question' => (string) $questions[0]['question'], 'options' => array_values($questions[0]['options'])];
    }

    /** @return array<int, array<string, mixed>> */
    private function suggestions(): array
    {
        return array_values($this->approval->payload['permission_suggestions'] ?? []);
    }

    /** "Sempre: Bash(npm test:*)", como o modal do Cockpit. */
    private function suggestionLabel(array $suggestion): string
    {
        $rules = array_filter(array_map(
            fn ($r) => isset($r['ruleContent']) ? "{$r['toolName']}({$r['ruleContent']})" : ($r['toolName'] ?? null),
            $suggestion['rules'] ?? [],
        ));

        return match (true) {
            $rules !== [] => '♾ Sempre: '.implode(', ', $rules),
            isset($suggestion['mode']) => "♾ Mudar para {$suggestion['mode']}",
            isset($suggestion['directories']) => '♾ Liberar '.implode(', ', $suggestion['directories']),
            default => '♾ Permitir sempre',
        };
    }

    private function planTask(): bool
    {
        return $this->approval->status === Approval::PENDING
            && app(AssistantTasks::class)->planningTask($this->approval->project) !== null;
    }
}
