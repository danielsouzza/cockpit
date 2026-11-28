<?php

namespace App\Http\Controllers\Api;

use App\Domain\Agents\DTOs\AgentEventData;
use App\Domain\Agents\Services\IngestAgentEventService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreAgentEventRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;

class AgentEventController extends Controller
{
    public function __construct(private readonly IngestAgentEventService $ingest) {}

    public function store(StoreAgentEventRequest $request): JsonResponse
    {
        try {
            $agentSession = $this->ingest->handle(AgentEventData::fromArray($request->validated()));
        } catch (ModelNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json(['id' => $agentSession->id, 'status' => $agentSession->status], 201);
    }
}
