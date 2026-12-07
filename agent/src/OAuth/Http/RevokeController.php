<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Quansitech\Cmf\Agent\OAuth\ClientAuthenticator;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;

/**
 * RFC 7009 token revocation. The client must authenticate as the client that
 * owns the token; only a token in that client's OAuth grant is revoked. A
 * request for an unknown / foreign / non-OAuth token still answers 200 with an
 * empty body, so a caller cannot probe for valid tokens.
 */
final class RevokeController
{
    public function __construct(
        private readonly ClientAuthenticator $authenticator,
        private readonly OAuthIssuer $issuer,
    ) {}

    public function revoke(Request $request): Response|JsonResponse
    {
        try {
            $client = $this->authenticator->authenticate($request);

            $token = $request->input('token');

            if (is_string($token) && $token !== '') {
                $this->issuer->revokeForClient($client, $token);
            }
        } catch (OAuthException $exception) {
            return response()->json([
                'error' => $exception->error,
                'error_description' => $exception->errorDescription !== '' ? $exception->errorDescription : $exception->error,
            ], $exception->status)
                ->header('Cache-Control', 'no-store')
                ->header('Pragma', 'no-cache');
        }

        return response('', 200)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }
}
