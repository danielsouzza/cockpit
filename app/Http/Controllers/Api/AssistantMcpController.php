<?php

namespace App\Http\Controllers\Api;

use App\Domain\Assistant\AssistantWorkspace;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Servidores MCP do próprio assistente (ferramentas listar/adicionar/
 * remover_mcp do MCP projects). Adicionar e remover passam pela
 * aprovação do usuário antes de chegar aqui (AssistantWorkspace::ASK_TOOLS).
 * Entram quando o assistente reinicia, no fim do turno.
 */
class AssistantMcpController extends Controller
{
    public function __construct(private readonly AssistantWorkspace $workspace) {}

    public function index(): JsonResponse
    {
        return response()->json(['servers' => $this->summary()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', Rule::notIn([AssistantWorkspace::OWN_SERVER, 'cockpit'])],
            'config' => ['required', 'array'],
            'config.type' => ['sometimes', Rule::in(['stdio', 'http', 'sse'])],
            'config.url' => ['required_if:config.type,http,sse', 'prohibits:config.command', 'nullable', 'url:http,https'],
            'config.headers' => ['sometimes', 'array'],
            'config.headers.*' => ['string'],
            'config.command' => ['required_without:config.url', 'nullable', 'string'],
            'config.args' => ['sometimes', 'array'],
            'config.args.*' => ['string'],
            'config.env' => ['sometimes', 'array'],
            'config.env.*' => ['string'],
        ], [
            'name.regex' => 'Nome só com letras, números, - e _.',
            'name.not_in' => 'Esse nome é do Cockpit.',
            'config.command.required_without' => 'Mande url (servidor remoto) ou command (local).',
        ])->validate();

        $config = $data['config'];
        $config['type'] ??= isset($config['url']) ? 'http' : 'stdio';
        $existed = array_key_exists($data['name'], $this->workspace->mcpServers());

        $this->workspace->addMcpServer($data['name'], array_filter($config, fn ($v) => $v !== null));

        return response()->json([
            'message' => ($existed ? "{$data['name']} atualizado." : "{$data['name']} adicionado.")
                .' Entra quando você terminar esta resposta: o Cockpit te reinicia continuando a conversa.'
                .' Se pedir login, o usuário clica em Autenticar em Servidores MCP (menu /).',
            'servers' => $this->summary(),
        ]);
    }

    public function destroy(string $name): JsonResponse
    {
        if (! $this->workspace->removeMcpServer($name)) {
            return response()->json(['message' => "Não há servidor {$name}."], 404);
        }

        return response()->json([
            'message' => "{$name} removido. Sai quando você terminar esta resposta.",
            'servers' => $this->summary(),
        ]);
    }

    /** Sem headers/env: podem ter token. */
    private function summary(): array
    {
        return collect($this->workspace->mcpServers())
            ->map(fn (array $c, string $name) => [
                'name' => $name,
                'type' => $c['type'] ?? (isset($c['url']) ? 'http' : 'stdio'),
                'target' => $c['url'] ?? trim(($c['command'] ?? '').' '.implode(' ', $c['args'] ?? [])),
            ])
            ->values()
            ->all();
    }
}
