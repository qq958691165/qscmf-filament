<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth;

use RuntimeException;

/**
 * An OAuth 2.1 protocol error that maps onto a JSON error response.
 */
final class OAuthException extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        public readonly string $errorDescription = '',
        public readonly int $status = 400,
        public readonly array $extra = [],
    ) {
        parent::__construct($errorDescription !== '' ? $errorDescription : $error);
    }
}
