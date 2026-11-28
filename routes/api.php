<?php

use App\Http\Controllers\Api\AgentEventController;
use App\Http\Controllers\Api\AgentSessionExitController;
use Illuminate\Support\Facades\Route;

Route::middleware('cockpit.hook')->group(function () {
    Route::post('/agent-events', [AgentEventController::class, 'store']);
    Route::post('/agent-sessions/{agentSession}/exited', AgentSessionExitController::class);
});
