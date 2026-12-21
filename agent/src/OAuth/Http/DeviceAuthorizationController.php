<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Quansitech\Cmf\Agent\OAuth\ClientAuthenticator;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;

/** RFC 8628-style device authorization endpoint. */
final class DeviceAuthorizationController
{
    public function __construct(
        private readonly ClientAuthenticator $authenticator,
        private readonly OAuthIssuer $issuer,
    ) {}

    public function authorize(Request $request): JsonResponse
    {
        try {
            $client = $this->authenticator->authenticate($request);
            if (! $client->allowsGrant('urn:ietf:params:oauth:grant-type:device_code')) {
                throw new OAuthException('unauthorized_client', 'Client may not use the device code grant.');
            }

            $result = $this->issuer->startDeviceAuthorization(
                $client,
                $this->issuer->normalizeScopes($request->input('scope')),
                $client->tenant_slug,
            );

            return response()->json([
                'device_code' => $result['device_code'],
                'user_code' => $result['user_code'],
                'verification_uri' => url('/'.trim((string) config('cmf-agent.oauth.path', 'oauth'), '/').'/device'),
                'verification_uri_complete' => url('/'.trim((string) config('cmf-agent.oauth.path', 'oauth'), '/').'/device?user_code='.rawurlencode($result['user_code'])),
                'expires_in' => $result['expires_in'],
                'interval' => $result['interval'],
            ], 200)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
        } catch (OAuthException $exception) {
            return response()->json([
                'error' => $exception->error,
                'error_description' => $exception->errorDescription !== '' ? $exception->errorDescription : $exception->error,
            ], $exception->status)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
        }
    }
}
