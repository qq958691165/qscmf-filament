<?php

declare(strict_types=1);

use Filament\Http\Middleware\Authenticate;
use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\OAuth\Http\AuthorizeController;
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
$limits = (array) config('cmf-agent.oauth.rate_limits', []);
$authorizeLimit = (string) ($limits['authorize'] ?? '30,1');
$registerLimit = (string) ($limits['register'] ?? '10,60');

Route::middleware('web')->group(function () use ($prefix, $authorizeLimit): void {
    Route::get($prefix.'/authorize', [AuthorizeController::class, 'show'])
        ->middleware(['throttle:'.$authorizeLimit, SetUpCmfPanel::class, Authenticate::class])
        ->name('cmf-agent.oauth.authorize');

    Route::post($prefix.'/authorize', [AuthorizeController::class, 'submit'])
        ->middleware(['throttle:'.$authorizeLimit, SetUpCmfPanel::class, Authenticate::class])
        ->block(10, 10)
        ->name('cmf-agent.oauth.authorize.submit');
});

// Token and revocation are throttled per IP + client by the named limiters
// registered in CmfAgentServiceProvider::registerOAuthRateLimiters().
Route::post($prefix.'/token', [TokenController::class, 'token'])
    ->middleware('throttle:cmf-agent-oauth-token')
    ->name('cmf-agent.oauth.token');

Route::post($prefix.'/revoke', [RevokeController::class, 'revoke'])
    ->middleware('throttle:cmf-agent-oauth-revoke')
    ->name('cmf-agent.oauth.revoke');

if ((bool) config('cmf-agent.oauth.dynamic_client_registration', true)) {
    Route::post($prefix.'/register', [RegisterController::class, 'register'])
        ->middleware('throttle:'.$registerLimit)
        ->name('cmf-agent.oauth.register');
}

// RFC 9728 protected-resource metadata. The optional path tail follows the MCP
// resource path (e.g. /.well-known/oauth-protected-resource/mcp).
Route::get('/.well-known/oauth-protected-resource/{path?}', [MetadataController::class, 'protectedResource'])
    ->where('path', '.*')
    ->name('cmf-agent.oauth.protected-resource');

Route::get('/.well-known/oauth-authorization-server', [MetadataController::class, 'authorizationServer'])
    ->name('cmf-agent.oauth.authorization-server');
