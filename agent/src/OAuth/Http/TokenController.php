<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Quansitech\Cmf\Agent\OAuth\ClientAuthenticator;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;

/**
 * The token endpoint (RFC 6749 §4.1.3 / §6). It carries no session, so the
 * client authenticates using the method it registered; a confidential client
 * must prove its secret, a public client must present none.
 */
final class TokenController
{
    public function __construct(
        private readonly ClientAuthenticator $authenticator,
        private readonly OAuthIssuer $issuer,
    ) {}

    public function token(Request $request): JsonResponse
    {
        try {
            $client = $this->authenticator->authenticate($request);

            $grant = (string) $request->input('grant_type', '');

            if (! $client->allowsGrant($grant)) {
                if ($grant === 'refresh_token') {
                    $refresh = $request->input('refresh_token');

                    if (is_string($refresh) && $refresh !== '') {
                        $this->issuer->revokeRefreshTokenForDisallowedClient($client->client_id, $refresh);
                    }
                }

                throw new OAuthException('unauthorized_client', 'Client may not use this grant type.');
            }

            $result = match ($grant) {
                'authorization_code' => $this->authorizationCode($request, $client),
                'refresh_token' => $this->refreshToken($request, $client->client_id, $client->name),
                'urn:ietf:params:oauth:grant-type:device_code' => $this->deviceCode($request, $client),
                default => throw new OAuthException('unsupported_grant_type', 'Unsupported grant_type.'),
            };

            return $this->ok($result);
        } catch (OAuthException $exception) {
            return $this->error($exception);
        }
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>}
     */
    /** @return array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>} */
    private function deviceCode(Request $request, \Quansitech\Cmf\Agent\OAuth\Models\OAuthClient $client): array
    {
        $deviceCode = $request->input('device_code');
        if (! is_string($deviceCode) || $deviceCode === '') {
            throw new OAuthException('invalid_request', 'device_code is required.');
        }

        $row = $this->issuer->findDeviceCode($deviceCode);
        if ($row === null || $row->client_id !== $client->client_id) {
            throw new OAuthException('invalid_grant', 'The device code is invalid for this client.');
        }

        $status = $this->issuer->devicePollStatus($row);
        if ($status['status'] === 'authorization_pending') {
            throw new OAuthException('authorization_pending', 'Waiting for the user to approve the device.');
        }
        if ($status['status'] === 'slow_down') {
            // RFC 8628 §3.5：slow_down 要带上放宽后的间隔，脚本据此调大轮询周期。
            throw new OAuthException('slow_down', 'Poll more slowly.', 400, ['interval' => $status['interval']]);
        }

        // 审批时校验过租户归属，兑换时再校验一次：审批到兑换之间成员关系可能被收回。
        // 令牌端点没有浏览器会话，按配置解析 CMF 面板（与 SetUpCmfPanel 同一个面板）。
        $panel = Filament::getCurrentPanel() ?? Filament::getPanel((string) config('cmf-agent.panel', 'admin'));
        $tenantIsBound = $panel !== null && $panel->hasTenancy();

        return $this->issuer->exchangeDeviceCode(
            $client,
            $deviceCode,
            (array) ($row->scopes ?? []),
            $tenantIsBound ? static fn (string $slug): ?Model => DeviceController::resolveTenant($panel, $slug) : null,
        );
    }

    private function authorizationCode(Request $request, \Quansitech\Cmf\Agent\OAuth\Models\OAuthClient $client): array
    {
        $code = $request->input('code');
        $redirectUri = $request->input('redirect_uri');
        $verifier = $request->input('code_verifier');

        if (! is_string($code) || $code === '' || ! is_string($redirectUri) || ! is_string($verifier) || $verifier === '') {
            throw new OAuthException('invalid_request', 'code, redirect_uri and code_verifier are required.');
        }

        return $this->issuer->exchangeCode(
            $client->client_id,
            $client->name,
            $code,
            $redirectUri,
            $verifier,
            $client->allowsGrant('refresh_token'),
        );
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>}
     */
    private function refreshToken(Request $request, string $clientId, string $clientName): array
    {
        $refresh = $request->input('refresh_token');

        if (! is_string($refresh) || $refresh === '') {
            throw new OAuthException('invalid_request', 'refresh_token is required.');
        }

        return $this->issuer->refresh($clientId, $clientName, $refresh);
    }

    /**
     * @param  array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>}  $result
     */
    private function ok(array $result): JsonResponse
    {
        $scope = $result['scopes'];

        if ($result['refresh_token'] !== null) {
            $scope[] = 'offline_access';
        }

        $payload = [
            'access_token' => $result['access_token'],
            'token_type' => 'Bearer',
            'expires_in' => $result['expires_in'],
            'scope' => implode(' ', array_values(array_unique($scope))),
        ];

        if ($result['refresh_token'] !== null) {
            $payload['refresh_token'] = $result['refresh_token'];
        }

        return response()->json($payload)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    private function error(OAuthException $exception): JsonResponse
    {
        return response()->json([
            'error' => $exception->error,
            'error_description' => $exception->errorDescription !== '' ? $exception->errorDescription : $exception->error,
            ...$exception->extra,
        ], $exception->status)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }
}
