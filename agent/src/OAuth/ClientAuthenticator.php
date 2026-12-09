<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth;

use Illuminate\Http\Request;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;

/**
 * Authenticates an OAuth client on the token and revocation endpoints. The
 * client must present credentials using the token_endpoint_auth_method it
 * registered: a confidential client by client_secret_basic or
 * client_secret_post, a public client with no secret at all. A public client
 * that sends a secret, or a confidential client that presents none / the
 * wrong method / the wrong secret, is refused with invalid_client.
 */
final class ClientAuthenticator
{
    public function __construct(private readonly OAuthClientRegistry $registry) {}

    /** @throws OAuthException */
    public function authenticate(Request $request): OAuthClient
    {
        [$clientId, $secret] = $this->credentials($request);

        $client = $this->registry->find($clientId);

        if (! $client instanceof OAuthClient) {
            throw new OAuthException('invalid_client', 'Client authentication failed.', 401);
        }

        $method = $this->method($request);

        if ($client->isPublic()) {
            if ($method !== 'none') {
                throw new OAuthException('invalid_client', 'A public client must not present a client secret.', 401);
            }

            return $client;
        }

        if ($method === 'none' || $method !== $client->token_endpoint_auth_method) {
            throw new OAuthException('invalid_client', 'Client authentication method does not match registration.', 401);
        }

        if (! $this->registry->verifySecret($client, $secret)) {
            throw new OAuthException('invalid_client', 'Client authentication failed.', 401);
        }

        return $client;
    }

    /**
     * The authentication method the request actually used, so it can be checked
     * against the registration rather than merely accepted.
     */
    public function method(Request $request): string
    {
        return ClientCredentials::from($request)['method'];
    }

    /** @return array{0: string, 1: string|null} */
    public function credentials(Request $request): array
    {
        $credentials = ClientCredentials::from($request);

        return [$credentials['id'], $credentials['secret']];
    }
}
