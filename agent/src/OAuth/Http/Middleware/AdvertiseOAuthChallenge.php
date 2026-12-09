<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Points an MCP caller at the protected-resource metadata when the MCP request
 * is refused (401/403), so a client can discover how to sign in (RFC 9728 §5).
 *
 * It is installed as the OUTERMOST entry of the MCP middleware chain so it can
 * see refusals produced anywhere below it — including the 401 that
 * auth:sanctum raises as an exception and the 403 from the authorization gate.
 */
final class AdvertiseOAuthChallenge
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);
        } catch (AuthenticationException $exception) {
            // auth:sanctum throws for a missing/invalid bearer; turn that into the
            // same 401 this middleware decorates instead of letting it escape the chain.
            $response = response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (in_array($response->getStatusCode(), [401, 403], true) && ! $response->headers->has('WWW-Authenticate')) {
            $response->headers->set('WWW-Authenticate', sprintf(
                'Bearer resource_metadata="%s"',
                url('/.well-known/oauth-protected-resource/'.trim($request->path(), '/')),
            ));
        }

        return $response;
    }
}
