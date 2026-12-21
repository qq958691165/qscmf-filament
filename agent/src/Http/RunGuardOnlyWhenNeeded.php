<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a stock MCP guard only when the request can use it.
 *
 * The stock chain (`auth:sanctum`, `AuthenticateAgent`) rejects anonymous
 * requests outright, which would hide `initialize`, `tools/list` and
 * `cmf_authenticate` from a client that has not authorized yet. Those two
 * middlewares still have to run for every other call: `auth:sanctum` resolves
 * the bearer token and switches the default guard, `AuthenticateAgent` enters
 * the workspace context. So instead of removing or reimplementing them, the
 * provider wraps each one as `RunGuardOnlyWhenNeeded:<its name>`:
 *
 * - a call that needs a credential runs them, and a token they cannot resolve
 *   becomes the same JSON 401 (with the device authorization endpoints) that a
 *   missing token gets, rather than Sanctum's bare exception;
 * - a public call with no bearer skips them entirely;
 * - a public call that DOES present a bearer still runs them, so
 *   `cmf_authenticate` can report "authorized" for a valid token — but a token
 *   it cannot resolve is ignored instead of failing the status check.
 */
final class RunGuardOnlyWhenNeeded
{
    /**
     * @param  string  $middleware  the wrapped middleware name, e.g. "auth:sanctum"
     */
    public function handle(Request $request, Closure $next, string $middleware): Response
    {
        $public = McpRequestScope::isPublic($request);

        if ($public && $request->bearerToken() === null) {
            return $next($request);
        }

        // Resolve the name exactly as the routing pipeline would, so route
        // aliases keep their parameters ("auth:sanctum" -> Authenticate, sanctum).
        [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, null);
        $class = app('router')->getMiddleware()[$name] ?? $name;
        $arguments = $parameters === null || $parameters === '' ? [] : explode(',', $parameters);

        try {
            return app($class)->handle($request, $next, ...$arguments);
        } catch (AuthenticationException) {
            return $public ? $next($request) : AuthorizeMcpAccess::unauthenticated();
        }
    }
}
