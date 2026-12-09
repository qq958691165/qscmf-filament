<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Http\Controllers\ChatPrestartController;

/*
 * 首轮流式辅助端点。注册在面板的 authenticatedTenantRoutes 组内
 * （见 AgentPlugin::register），与 packstub 的 chat 端点同组、同鉴权、同 URL 前缀。
 * 命名与 vendor 的 packstub-agents.* 端点保持同一前缀，面板会自动补 filament.{panelId}. 前缀。
 */
Route::post('packstub-agents/chat/prestart', ChatPrestartController::class)
    ->name('packstub-agents.prestart');
