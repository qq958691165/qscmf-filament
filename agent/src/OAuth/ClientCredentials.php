<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth;

use Illuminate\Http\Request;

/**
 * The single place that decides which client identity a request claims to be.
 * A confidential client authenticates with HTTP Basic, optionally posting its
 * secret in the body; a public client presents no secret. Both the token /
 * revocation authentication check and the rate limiter resolve the identity
 * here, so a client cannot authenticate as one id while being throttled under
 * another (for example by rotating the body client_id while sending Basic).
 */
final class ClientCredentials
{
    /** @return array{id: string, secret: string|null, method: string} */
    public static function from(Request $request): array
    {
        $header = (string) $request->header('Authorization', '');

        if (str_starts_with($header, 'Basic ')) {
            $decoded = base64_decode(substr($header, 6), true);

            if ($decoded !== false && str_contains($decoded, ':')) {
                [$id, $secret] = explode(':', $decoded, 2);

                return [
                    'id' => urldecode($id),
                    'secret' => urldecode($secret),
                    'method' => 'client_secret_basic',
                ];
            }
        }

        $secret = $request->input('client_secret');

        return [
            'id' => (string) $request->input('client_id', ''),
            'secret' => is_string($secret) ? $secret : null,
            'method' => is_string($secret) && $secret !== '' ? 'client_secret_post' : 'none',
        ];
    }
}
