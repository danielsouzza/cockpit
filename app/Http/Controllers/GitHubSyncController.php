<?php

namespace App\Http\Controllers;

use App\Domain\Integrations\Services\GitHubSync;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Configurações → "Sincronizar com o gh do Mac" (ver GitHubSync). */
class GitHubSyncController extends Controller
{
    public function __invoke(GitHubSync $sync): JsonResponse
    {
        try {
            return response()->json($sync->run());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
