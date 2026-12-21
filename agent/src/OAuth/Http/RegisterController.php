<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Quansitech\Cmf\Agent\OAuth\OAuthClientRegistry;
use Quansitech\Cmf\Agent\OAuth\OAuthException;

/**
 * RFC 7591 dynamic client registration. Off unless config oauth.dynamic_client_registration
 * is true, in which case it is the only way a self-service MCP client gets a client_id.
 *
 * Invalid metadata is validated (type / length / response_types) before anything
 * is written and answered with the protocol's 400 invalid_client_metadata rather
 * than surfacing as an unhandled 500.
 */
final class RegisterController
{
    public function __construct(private readonly OAuthClientRegistry $registry) {}

    public function register(Request $request): JsonResponse
    {
        abort_unless((bool) config('cmf-agent.oauth.dynamic_client_registration', true), 404);

        try {
            $this->assertMetadata($request);

            $result = $this->registry->register([
                'client_name' => $request->input('client_name'),
                'redirect_uris' => $request->input('redirect_uris', []),
                'grant_types' => $request->input('grant_types'),
                'token_endpoint_auth_method' => $request->input('token_endpoint_auth_method', 'none'),
                'tenant_slug' => $request->input('tenant_slug'),
            ]);
        } catch (OAuthException $exception) {
            return $this->error($exception);
        } catch (InvalidArgumentException $exception) {
            return $this->error(new OAuthException('invalid_client_metadata', $exception->getMessage()));
        }

        $client = $result['client'];
        $secret = $result['secret'];

        $payload = [
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at?->getTimestamp() ?? time(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris(),
            'grant_types' => $client->grantTypes(),
            'response_types' => in_array('authorization_code', $client->grantTypes(), true) ? ['code'] : [],
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
            'scope' => implode(' ', \Quansitech\Cmf\Agent\OAuth\OAuthIssuer::SCOPES),
        ];

        if ($secret !== null) {
            $payload['client_secret'] = $secret;
            $payload['client_secret_expires_at'] = 0;
        }

        return response()->json($payload, 201)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    /** @throws OAuthException */
    private function assertMetadata(Request $request): void
    {
        $name = $request->input('client_name');

        if ($name !== null && (! is_string($name) || mb_strlen($name) > 255)) {
            throw new OAuthException('invalid_client_metadata', 'client_name must be a string of at most 255 characters.');
        }

        // 只用设备授权码的客户端没有回调地址，可以不传 redirect_uris；
        // 带 authorization_code 的客户端由 OAuthClientRegistry 要求至少一个。
        $redirectUris = $request->input('redirect_uris', []);

        if (! is_array($redirectUris)) {
            throw new OAuthException('invalid_client_metadata', 'redirect_uris must be an array of strings.');
        }

        foreach ($redirectUris as $uri) {
            if (! is_string($uri)) {
                throw new OAuthException('invalid_client_metadata', 'redirect_uris must be an array of strings.');
            }
        }

        $grantTypes = $request->input('grant_types');

        if ($grantTypes !== null && ! is_array($grantTypes)) {
            throw new OAuthException('invalid_client_metadata', 'grant_types must be an array of strings.');
        }

        if (is_array($grantTypes)) {
            foreach ($grantTypes as $grant) {
                if (! is_string($grant)) {
                    throw new OAuthException('invalid_client_metadata', 'grant_types must be an array of strings.');
                }
            }
        }

        $tenantSlug = $request->input('tenant_slug');

        if ($tenantSlug !== null && (! is_string($tenantSlug) || mb_strlen($tenantSlug) > 255)) {
            throw new OAuthException('invalid_client_metadata', 'tenant_slug must be a string of at most 255 characters.');
        }

        $authMethod = $request->input('token_endpoint_auth_method');

        if ($authMethod !== null && ! is_string($authMethod)) {
            throw new OAuthException('invalid_client_metadata', 'token_endpoint_auth_method must be a string.');
        }

        $responseTypes = $request->input('response_types');

        if ($responseTypes !== null) {
            if (! is_array($responseTypes) || ($responseTypes !== [] && $responseTypes !== ['code'])) {
                throw new OAuthException('invalid_client_metadata', 'Only response_types=[] or ["code"] are supported.');
            }
        }
    }

    private function error(OAuthException $exception): JsonResponse
    {
        return response()->json([
            'error' => $exception->error,
            'error_description' => $exception->errorDescription !== '' ? $exception->errorDescription : $exception->error,
        ], $exception->status)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }
}
