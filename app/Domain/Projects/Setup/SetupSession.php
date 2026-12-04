<?php

namespace App\Domain\Projects\Setup;

use App\Domain\Agents\Services\DispatchSessionService;
use App\Models\AgentSession;
use App\Models\Project;
use App\Models\Service;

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

    /**
     * "Com IA": pasta vazia (git init) → o Claude cria o projeto descrito.
     * Sessão em acceptEdits — arquivos sem perguntar, comandos ainda pedem.
     *
     * @param  array<int, Service>  $services  escolhidos no formulário (vazio = Claude decide)
     * @param  array{owner: ?string, private: bool}|null  $github
     */
    public function create(Project $project, string $description, array $services = [], ?array $github = null): AgentSession
    {
        $session = $project->agentSessions()->create([
            'status' => AgentSession::STATUS_IDLE,
            'permission_mode' => 'acceptEdits',
        ]);

        return $this->dispatcher->spawn($session, self::createPrompt($project, $description, $services, $github));
    }

    /**
     * @param  array<int, Service>  $services
     * @param  array{owner: ?string, private: bool}|null  $github
     */
    public static function createPrompt(Project $project, string $description, array $services = [], ?array $github = null): string
    {
        $url = "http://{$project->slug}.localhost";
        $chosen = array_map(fn (Service $s) => "{$s->name} ({$s->definition()['label']})", $services);
        $repo = $github ? trim(($github['owner'] ? "{$github['owner']}/" : '').$project->slug, '/') : null;

        $parts = [
            "Crie do zero, nesta pasta vazia (já com git init), o projeto descrito abaixo e deixe-o rodando no Cockpit em {$url} (é o que o preview abre).",
            'Descrição: «'.trim(preg_replace('/\s+/', ' ', $description)).'».',
            'Se a descrição não definir a stack, escolha uma adequada. Gere o esqueleto com os scaffolds oficiais (npm create vite, ng new, create-next-app, etc.) sem prompts interativos, e entregue uma base funcionando, não só arquivos vazios.',
            'Escreva um docker-compose.yml de desenvolvimento do próprio projeto: um serviço por parte (front, API, workers), código montado como volume e hot reload, sem publicar portas no host. O serviço que o navegador abre é a entrada; se houver API separada, faça o front alcançá-la pelo proxy do dev server.',
            $chosen
                ? 'Banco, cache e e-mail: use estes serviços do Cockpit: '.implode(', ', $chosen).' (criar_banco, conectar_servico).'
                : 'Banco, cache e e-mail: se o projeto precisar, use os serviços do Cockpit (criar_banco, conectar_servico, instalar_servico se faltar), sem criar containers de banco no compose.',
            'Depois chame configurar_compose com o arquivo, o serviço de entrada, a porta interna e em connect os serviços que acessam banco/redis do Cockpit; suba e confira com logs e testar até a página responder sem erro.',
            'Segredos e valores locais em .env fora do git (definir_env), com um .env.example versionado. README curto de como rodar.',
            'Faça o commit inicial.',
            $repo ? "Crie o repositório no GitHub e faça o push: gh repo create {$repo} ".(($github['private'] ?? true) ? '--private' : '--public').' --source . --push.' : null,
            'Não edite o código do Cockpit. No fim, resuma a stack, a estrutura e o que ficou pendente.',
        ];

        return implode(' ', array_filter($parts));
    }

    public static function prompt(Project $project, ?string $context = null): string
    {
        $url = "http://{$project->slug}.localhost";

        $parts = [
            "Configure este projeto pra rodar no Cockpit em {$url} (é o que o preview abre).",
            'Use as tools do MCP cockpit, começando por status.',
            $context ? trim(preg_replace('/\s+/', ' ', $context)) : null,
            'Escolha como rodar (configurar_node ou configurar_compose), suba e confira com logs e testar até a página responder sem erro; se falhar, ache a causa e corrija.',
            'Se for Android nativo (status mostra detected.android): configurar_android, subir e android_rodar até o app abrir no emulador (confira com android_snapshot).',
            'Banco de dados: se o projeto usa, crie com criar_banco (instale o serviço com instalar_servico se não houver nenhum) e grave as variáveis com definir_env, sem me perguntar. Redis e mail: conecte os do Cockpit se o projeto usar.',
            'Variáveis que você não consegue deduzir (chaves de API, tokens, URLs de serviços externos): me pergunte todas de uma vez e siga com o resto.',
            'Não altere arquivos versionados do projeto nem o código do Cockpit; se for preciso, me pergunte antes.',
            'No fim, resuma o que configurou e o que ficou pendente.',
        ];

        return implode(' ', array_filter($parts));
    }
}
