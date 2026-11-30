<?php

namespace App\Domain\Projects\Setup;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use App\Models\Project;

/**
 * "Deixar o Claude configurar": abre (ou reaproveita) o terminal do
 * projeto com um prompt pra ele fazer o projeto rodar no Cockpit usando
 * o MCP `cockpit` (ver SetupTools). Prompt numa linha só: se o processo
 * já existe, ele é digitado no terminal, e quebra de linha enviaria no
 * meio.
 */
class SetupSession
{
    public function __construct(private DispatchSessionService $dispatcher) {}

    public function start(Project $project, ?string $context = null): AgentSession
    {
        $session = $project->agentSessions()->latest('id')->first()
            ?? $project->agentSessions()->create(['status' => AgentSession::STATUS_IDLE]);

        return $this->dispatcher->spawn($session, self::prompt($project, $context));
    }

    public static function prompt(Project $project, ?string $context = null): string
    {
        $url = "http://{$project->slug}.localhost";

        $parts = [
            "Configure este projeto pra rodar no Cockpit em {$url} (é o que o preview abre).",
            'Use as tools do MCP cockpit, começando por status.',
            $context ? trim(preg_replace('/\s+/', ' ', $context)) : null,
            'Escolha como rodar (configurar_node ou configurar_compose), suba e confira com logs e testar até a página responder sem erro; se falhar, ache a causa e corrija.',
            'Banco de dados: se o projeto usa, crie com criar_banco (instale o serviço com instalar_servico se não houver nenhum) e grave as variáveis com definir_env, sem me perguntar. Redis e mail: conecte os do Cockpit se o projeto usar.',
            'Variáveis que você não consegue deduzir (chaves de API, tokens, URLs de serviços externos): me pergunte todas de uma vez e siga com o resto.',
            'Não altere arquivos versionados do projeto nem o código do Cockpit; se for preciso, me pergunte antes.',
            'No fim, resuma o que configurou e o que ficou pendente.',
        ];

        return implode(' ', array_filter($parts));
    }
}
