<?php

namespace App\Domain\Agents\DTOs;

/**
 * Shape of a single hook event as posted by the Stop/SubagentStop hook script.
 * See app/Domain/Agents/README.md for the wire contract.
 */
class AgentEventData
{
    /**
     * @param  array<int, string>|null  $filesChanged
     * @param  array{tool: string, input?: ?array, narration?: ?string, thinking?: ?string}|null  $step
     */
    public function __construct(
        public readonly string $projectPath,
        public readonly string $sessionId,
        public readonly string $status,
        public readonly ?string $summary = null,
        public readonly ?array $filesChanged = null,
        public readonly ?string $activity = null,
        public readonly ?string $lastMessage = null,
        public readonly ?string $hookEvent = null,
        public readonly ?array $step = null,
        public readonly ?int $contextTokens = null,
        public readonly ?array $cron = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromArray(array $validated): self
    {
        return new self(
            projectPath: $validated['project_path'],
            sessionId: $validated['session_id'],
            status: $validated['status'],
            summary: $validated['summary'] ?? null,
            filesChanged: $validated['files_changed'] ?? null,
            activity: $validated['activity'] ?? null,
            lastMessage: $validated['last_message'] ?? null,
            hookEvent: $validated['hook_event'] ?? null,
            step: $validated['step'] ?? null,
            contextTokens: isset($validated['context_tokens']) ? (int) $validated['context_tokens'] : null,
            cron: $validated['cron'] ?? null,
        );
    }
}
