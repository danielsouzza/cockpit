<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class OpenCodeSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return $this->runner('GET');
    }

    public function update(Request $request): JsonResponse
    {
        $validator = Validator::make($request->only('key'), [
            'key' => ['present', 'nullable', 'string', 'max:512', 'regex:/^\S+$/D'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => 'Informe uma chave de API válida.'], 422);
        }

        return $this->runner('PUT', ['key' => $validator->validated()['key']]);
    }

    private function runner(string $method, array $payload = []): JsonResponse
    {
        try {
            $response = Http::withToken(config('cockpit.hook_token'))
                ->acceptJson()
                ->timeout(35)
                ->send($method, rtrim(config('cockpit.agent_runner_url'), '/').'/settings/opencode', [
                    ...($method === 'PUT' ? ['json' => $payload] : []),
                ]);
        } catch (ConnectionException) {
            return response()->json(['message' => 'O runner está indisponível.'], 502);
        }

        $configured = $response->json('configured');
        if (! $response->successful() || ! is_bool($configured)) {
            return response()->json(['message' => 'Não foi possível acessar a configuração do OpenCode no runner.'], 502);
        }

        return response()->json(['configured' => $configured]);
    }
}
