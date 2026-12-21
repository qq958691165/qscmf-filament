<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Http\AgentConnectController;
use Quansitech\Cmf\Agent\Http\AgentConnectScriptController;

Route::get('/agent-connect', AgentConnectController::class)->name('cmf-agent.connect');
Route::get('/agent-connect/script.py', AgentConnectScriptController::class)->name('cmf-agent.connect.script');
