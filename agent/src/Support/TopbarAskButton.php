<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Illuminate\Support\Str;
use Packstub\Agents\Facades\Agents;

/**
 * Client-side visibility for the panel topbar "Ask …" button.
 *
 * Filament persists the topbar end across Livewire SPA navigations, so the
 * server-rendered hidden condition on the first page would stay stale. The
 * reactive button therefore re-evaluates the hidden route patterns against
 * the current URL after every navigation. Route name patterns are resolved to
 * URL regexes once on the server so the client never needs route names.
 */
final class TopbarAskButton
{
    /** @return list<string> */
    public static function hiddenUrlPatterns(): array
    {
        $patterns = [];
        $routes = app('router')->getRoutes();

        foreach ((array) Agents::askButtonHiddenOn() as $routePattern) {
            if (! is_string($routePattern) || $routePattern === '') {
                continue;
            }

            foreach ($routes as $route) {
                $name = $route->getName();

                if (! is_string($name) || ! Str::is($routePattern, $name)) {
                    continue;
                }

                $regex = self::routeUriRegex($route->uri());

                if ($regex !== null) {
                    $patterns[$regex] = $regex;
                }
            }
        }

        return array_values($patterns);
    }

    private static function routeUriRegex(string $uri): ?string
    {
        $regex = '^';

        foreach (explode('/', trim($uri, '/')) as $segment) {
            if ($segment === '') {
                continue;
            }

            if (preg_match('/^\{([^}]+)\}$/', $segment, $matches) === 1) {
                $regex .= str_ends_with($matches[1], '?') ? '(?:/[^/]+)?' : '/[^/]+';

                continue;
            }

            $regex .= '/'.str_replace(['\\#', '\\-'], ['#', '-'], preg_quote($segment, '#'));
        }

        // Return a bare regex source usable by JavaScript `new RegExp(...)` as
        // well as PHP `preg_match`; PHP callers add their own delimiter.
        return $regex.'/?$';

    }
}
