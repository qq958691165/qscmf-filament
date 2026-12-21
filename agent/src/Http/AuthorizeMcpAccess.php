<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware on the MCP route: decides what an unauthenticated caller
 * may do, and turns a missing credential into an actionable 401.
 *
 * Initialization, the tool list and cmf_authenticate are intentionally open so
 * a client can discover the device authorization flow. Any other JSON-RPC call
 * without a bearer token is answered here — before the stock Sanctum guard can
 * throw — as a JSON 401 that names the device authorization, token and
 * verification endpoints plus the public guide.
 *
 * Whether a presented token is valid and whether the person may use CMF agents
 * is decided further down: the stock guards resolve the token (see
 * RunGuardOnlyWhenNeeded) and EnforceMcpAccess checks the resolved person.
 */
final class AuthorizeMcpAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (McpRequestScope::isPublic($request)) {
            return $next($request);
        }

        // The person is resolved further down by the stock guard, so only a
        // missing header can be rejected here. EnforceMcpAccess checks the rest.
        return $request->bearerToken() === null ? self::unauthenticated() : $next($request);
    }

    /** 401 with everything a client needs to start device authorization. */
    public static function unauthenticated(): Response
    {
        $prefix = '/'.trim((string) config('cmf-agent.oauth.path', 'oauth'), '/');
        $resource = '/.well-known/oauth-protected-resource/'.trim((string) config('packstub-agents.mcp.path', 'mcp'), '/');

        return response()->json([
            'message' => 'Unauthenticated.',
            'error' => 'invalid_token',
            'guide_url' => ConnectInstructions::publicGuideUrl(),
            'oauth' => [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
                'device_authorization_endpoint' => url($prefix.'/device/code'),
                'token_endpoint' => url($prefix.'/token'),
                'verification_endpoint' => url($prefix.'/device'),
                'protected_resource_metadata' => url($resource),
            ],
        ], 401)->header('WWW-Authenticate', 'Bearer resource_metadata="'.url($resource).'"');
    }

    /** 403 for a person who may not use CMF agents at all; re-login would not help. */
    public static function forbidden(): Response
    {
        return response()->json([
            'message' => 'Forbidden.',
            'error' => 'insufficient_permissions',
            'detail' => 'The signed-in person may not use CMF agents. Do not sign in again; ask for the required role.',
        ], 403);
    }

    /**
     * Whether this token may reach CMF agents at all: a supported panel with the
     * CMF plugin, a person who currently holds Manage:AgentToken, and a token
     * that is not a wildcard.
     *
     * The token's read/write abilities are deliberately not consulted. A CMF
     * access token only says who is calling; what that person may do is decided
     * per request by the business tools themselves (current role, tenant, tool
     * availability, business Policy and data range).
     */
    public static function permits(Authenticatable $actor, mixed $token): bool
    {
        $abilities = array_values(array_filter(
            (array) ($token->abilities ?? []),
            static fn (mixed $ability): bool => is_string($ability),
        ));

        $panel = Filament::getCurrentPanel();

        return $panel !== null
            && AgentPlugin::supportsPanel($panel)
            && $panel->hasPlugin(AgentPlugin::ID)
            && Gate::forUser($actor)->allows(AgentPlugin::MANAGE_TOKENS)
            && ! in_array('*', $abilities, true);
    }
}
