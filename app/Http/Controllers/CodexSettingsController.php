<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class CodexSettingsController extends Controller
{
    public function index(): JsonResponse
    {
        return $this->runner('GET');
    }

    public function store(Request $request): JsonResponse
    {
        return $this->runner('POST', $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'key' => ['nullable', 'string', 'max:512', 'regex:/^\S+$/D'],
        ]));
    }

    public function update(Request $request, string $account): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:login,cancel,logout'],
            'key' => ['nullable', 'string', 'max:512', 'regex:/^\S+$/D'],
        ]);

        return $this->runner('PUT', $data, '/'.$account);
    }

    private function runner(string $method, array $payload = [], string $suffix = ''): JsonResponse
    {
        try {
            $response = Http::withToken(config('cockpit.hook_token'))
                ->acceptJson()
                ->timeout(65)
                ->send($method, rtrim(config('cockpit.agent_runner_url'), '/').'/settings/codex'.$suffix, [
                    ...($method === 'GET' ? [] : ['json' => $payload]),
                ]);
        } catch (ConnectionException) {
            return response()->json(['message' => 'O runner está indisponível.'], 502);
        }

        return response()->json($response->json() ?? ['message' => 'Resposta inválida do runner.'], $response->status());
    }
}
