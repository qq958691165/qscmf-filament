<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Support;

/**
 * PKCE (RFC 7636) helpers: S256 only.
 */
final class Pkce
{
    public static function isValidVerifier(string $verifier): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier);
    }

    /**
     * A code_challenge is the base64url encoding of a SHA-256 digest (S256),
     * so it is 43 characters drawn from the base64url alphabet. Any other
     * shape is rejected before a code is ever issued.
     */
    public static function isValidChallenge(string $challenge): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge);
    }

    public static function challenge(string $verifier): string
    {
        return self::base64Url(hash('sha256', $verifier, true));
    }

    public static function verify(string $verifier, string $challenge): bool
    {
        if (! self::isValidVerifier($verifier) || ! self::isValidChallenge($challenge)) {
            return false;
        }

        return hash_equals($challenge, self::challenge($verifier));
    }

    public static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function random(int $bytes = 32): string
    {
        return self::base64Url(random_bytes($bytes));
    }
}
