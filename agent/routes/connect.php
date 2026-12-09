<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Http\AgentConnectController;

/*
 * 公开接入说明页：匿名可访问，刻意不挂 web 组（没有会话、Cookie、CSRF），
 * 也不依赖面板路由与 OAuth 路由是否注册——开关关闭时页面自己显示维护态。
 */
Route::get('/agent-connect', AgentConnectController::class)->name('cmf-agent.connect');
