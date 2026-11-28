<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared-secret auth for the Stop/SubagentStop hook script. Not user auth —
 * just keeps randoms off the ingest endpoint. Token lives in COCKPIT_HOOK_TOKEN.
 */
class VerifyCockpitHookToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = config('cockpit.hook_token');

        if (! $expected || ! hash_equals($expected, (string) $request->bearerToken())) {
            abort(401, 'Invalid or missing hook token.');
        }

        return $next($request);
    }
}
