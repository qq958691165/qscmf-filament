<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Packstub\Agents\Mcp\AgentTool;
use Symfony\Component\HttpFoundation\Response;

/**
 * Last middleware on the MCP route: the credential resolved by the stock
 * guards must actually be allowed to use CMF agents.
 *
 * Runs after `auth:sanctum` (which resolves the bearer and switches the
 * default guard) and `AuthenticateAgent` (which enters the workspace), so it
 * looks the person up through the default guard rather than the panel's. A
 * token the guards could not resolve gets the same actionable 401 as a missing
 * one; a person who may not use CMF agents gets 403, never another login.
 * The checks run on every request, so a role change takes effect immediately.
 */
final class EnforceMcpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = AgentTool::accessToken();
        $actor = $token === null ? null : auth()->user();

        if (McpRequestScope::isPublic($request)) {
                        // 公开入口只对“没有可用身份”的人公开：无令牌、或令牌无法解析（守卫抛
            // AuthenticationException，这里按匿名处理）时才放行。一旦带来的是有效令牌，
            // 权限判定就与业务调用一致：没有 Manage:AgentToken 就是 403，而不是
            // 200 + 设备授权说明——重新授权拿不到新东西，只有角色变化才行。
            if ($token === null || ! $actor instanceof Authenticatable) {
                return $next($request);
            }

            return AuthorizeMcpAccess::permits($actor, $token) ? $next($request) : AuthorizeMcpAccess::forbidden();
        }

        if ($token === null || ! $actor instanceof Authenticatable) {
            return AuthorizeMcpAccess::unauthenticated();
        }

        if (! AuthorizeMcpAccess::permits($actor, $token)) {
            return AuthorizeMcpAccess::forbidden();
        }

        return $next($request);
    }
}
