<?php

namespace App\Http\Controllers;

use App\Domain\Host\KeepAwake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manter o computador acordado: Configurações (rotas web) e o assistente
 * (ferramenta keep_awake do MCP projects, rota da API). Ver KeepAwake.
 */
class KeepAwakeController extends Controller
{
    public function __construct(private readonly KeepAwake $keepAwake) {}

    public function status(): JsonResponse
    {
        return response()->json($this->keepAwake->status());
    }

    public function update(Request $request): JsonResponse
    {
        // fetch()/MCP: erro em JSON, não o redirect com erros das rotas web.
        if (! is_bool($request->input('on'))) {
            return response()->json(['message' => 'on deve ser true ou false.'], 422);
        }

        $this->keepAwake->set($request->input('on'));

        return response()->json($this->keepAwake->status());
    }
}
