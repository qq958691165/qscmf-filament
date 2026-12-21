<?php

declare(strict_types=1);

use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\OAuth\Http\AuthorizeController;
use Quansitech\Cmf\Agent\OAuth\Http\DeviceAuthorizationController;
use Quansitech\Cmf\Agent\OAuth\Http\DeviceController;
use Quansitech\Cmf\Agent\OAuth\Http\MetadataController;
use Quansitech\Cmf\Agent\OAuth\Http\Middleware\SetUpCmfPanel;
use Quansitech\Cmf\Agent\OAuth\Http\RegisterController;
use Quansitech\Cmf\Agent\OAuth\Http\RevokeController;
use Quansitech\Cmf\Agent\OAuth\Http\TokenController;

/*
 * OAuth 2.1 authorization server routes. Only loaded when cmf-agent.oauth.enabled
 * and the MCP endpoint are both on (see CmfAgentServiceProvider::boot()).
 */

$prefix = trim((string) config('cmf-agent.oauth.path', 'oauth'), '/');

// Each anonymous endpoint uses its own named limiter (see
// CmfAgentServiceProvider::registerOAuthRateLimiters()), so /mcp,
// /oauth/register and /oauth/authorize never share a counter or a window.
Route::middleware('web')->group(function () use ($prefix): void {
    Route::get($prefix.'/authorize', [AuthorizeController::class, 'show'])
        ->middleware(['throttle:cmf-agent-oauth-authorize', SetUpCmfPanel::class, Authenticate::class])
        ->name('cmf-agent.oauth.authorize');

    Route::post($prefix.'/authorize', [AuthorizeController::class, 'submit'])
        ->middleware(['throttle:cmf-agent-oauth-authorize', SetUpCmfPanel::class, Authenticate::class])
        ->block(10, 10)
        ->name('cmf-agent.oauth.authorize.submit');
});

// Token and revocation are throttled per IP + client by the named limiters
// registered in CmfAgentServiceProvider::registerOAuthRateLimiters().
// Device authorization: script obtains a code, user confirms in a browser.
Route::post($prefix.'/device/code', [DeviceAuthorizationController::class, 'authorize'])
    ->middleware('throttle:cmf-agent-oauth-token')
    ->name('cmf-agent.oauth.device.code');
Route::get($prefix.'/device', [DeviceController::class, 'show'])
    ->middleware(['web', SetUpCmfPanel::class])
    ->name('cmf-agent.oauth.device');
Route::post($prefix.'/device', [DeviceController::class, 'submit'])
    ->middleware(['web', SetUpCmfPanel::class, Authenticate::class])
    ->name('cmf-agent.oauth.device.submit');

Route::post($prefix.'/token', [TokenController::class, 'token'])
    ->middleware('throttle:cmf-agent-oauth-token')
    ->name('cmf-agent.oauth.token');

Route::post($prefix.'/revoke', [RevokeController::class, 'revoke'])
    ->middleware('throttle:cmf-agent-oauth-revoke')
    ->name('cmf-agent.oauth.revoke');

if ((bool) config('cmf-agent.oauth.dynamic_client_registration', true)) {
    Route::post($prefix.'/register', [RegisterController::class, 'register'])
        ->middleware('throttle:cmf-agent-oauth-register')
        ->name('cmf-agent.oauth.register');
}

// RFC 9728 protected-resource metadata. The optional path tail follows the MCP
// resource path (e.g. /.well-known/oauth-protected-resource/mcp).
Route::get('/.well-known/oauth-protected-resource/{path?}', [MetadataController::class, 'protectedResource'])
    ->where('path', '.*')
    ->name('cmf-agent.oauth.protected-resource');

Route::get('/.well-known/oauth-authorization-server', [MetadataController::class, 'authorizationServer'])
    ->name('cmf-agent.oauth.authorization-server');
