<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Packstub\Agents\Support\AgentTokens;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;

/**
 * RFC 9728 (protected resource metadata) and RFC 8414 (authorization server
 * metadata). Both are public and unauthenticated: they are how an MCP client
 * discovers where to sign in.
 */
final class MetadataController
{
    public function __construct(private readonly OAuthIssuer $issuer) {}

    public function protectedResource(Request $request): JsonResponse
    {
        // The path tail follows the MCP resource path (RFC 9728 §3.1): a request
        // for /.well-known/oauth-protected-resource/mcp describes the /mcp resource.
        $path = trim((string) $request->route('path', ''), '/');

        return $this->json($request, [
            'resource' => $path !== '' ? url('/'.$path) : AgentTokens::mcpUrl(),
            'authorization_servers' => [url('/')],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => OAuthIssuer::SCOPES,
        ]);
    }

    public function authorizationServer(Request $request): JsonResponse
    {
        $base = $this->base();

        $payload = [
            'issuer' => url('/'),
            'authorization_endpoint' => $base.'/authorize',
            'token_endpoint' => $base.'/token',
            'revocation_endpoint' => $base.'/revoke',
            'scopes_supported' => OAuthIssuer::SCOPES,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code'],
            'device_authorization_endpoint' => url('/'.trim((string) config('cmf-agent.oauth.path', 'oauth'), '/').'/device/code'),
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
        ];

        // Only advertise registration when dynamic registration is actually on.
        if ((bool) config('cmf-agent.oauth.dynamic_client_registration', true) && Route::has('cmf-agent.oauth.register')) {
            $payload['registration_endpoint'] = $base.'/register';
        }

        return $this->json($request, $payload);
    }

    /** @param  array<string, mixed>  $payload */
    private function json(Request $request, array $payload): JsonResponse
    {
        return response()->json($payload)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    private function base(): string
    {
        return url(trim((string) config('cmf-agent.oauth.path', 'oauth'), '/'));
    }
}
