<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the configured panel the current one before Filament's auth middleware
 * runs, so the consent screen authenticates against the same guard as the panel.
 */
final class SetUpCmfPanel
{
    public function handle(Request $request, Closure $next): Response
    {
        $panelId = (string) config('cmf-agent.panel', 'admin');

        if ($panelId !== '' && Filament::getPanel($panelId) !== null) {
            Filament::setCurrentPanel($panelId);
        }

        return $next($request);
    }
}
