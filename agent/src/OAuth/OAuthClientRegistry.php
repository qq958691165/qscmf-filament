<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth;

use InvalidArgumentException;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;

/**
 * Resolves registered OAuth clients: dynamic registrations stored in the
 * database plus first-party clients declared in config. Secrets are stored
 * as HMAC-SHA256 with the application key, never in plain text.
 *
 * URI validation is centralised here and applied to dynamically registered,
 * statically configured and incoming redirect_uri values alike, so none of
 * the three paths can drift into accepting a wildcard, a fragment, embedded
 * userinfo or a non-loopback http target.
 */
final class OAuthClientRegistry
{
    private const AUTH_METHODS = ['none', 'client_secret_basic', 'client_secret_post'];

    public function find(?string $clientId): ?OAuthClient
    {
        if (! is_string($clientId) || $clientId === '') {
            return null;
        }

        $client = OAuthClient::query()->where('client_id', $clientId)->first();

        if ($client instanceof OAuthClient) {
            // MySQL's default utf8mb4_unicode_ci collation makes the WHERE clause
            // case-insensitive (and PAD SPACE), so a differently-cased or padded id can
            // resolve to a stored client. That would let authentication claim a client
            // while the rate limiter buckets a different spelling separately. Only a
            // byte-for-byte identical id may be accepted.
            if (! hash_equals((string) $client->client_id, $clientId)) {
                return null;
            }

            return $client->isRevoked() ? null : $client;
        }

        return $this->configuredClient($clientId);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{client: OAuthClient, secret: string|null}
     */
    public function register(array $meta): array
    {
        $rawName = $meta['client_name'] ?? $meta['name'] ?? '';
        $name = is_string($rawName) ? trim($rawName) : '';
        $rawRedirectUris = (array) ($meta['redirect_uris'] ?? []);

        $method = $meta['token_endpoint_auth_method'] ?? 'none';

        if ($method === null) {
            $method = 'none';
        }

        // Validate the type before any string cast: casting an array trips a PHP
        // warning Laravel turns into an exception the controller cannot map to a 400.
        if (! is_string($method) || ! in_array($method, self::AUTH_METHODS, true)) {
            throw new InvalidArgumentException('Unsupported token_endpoint_auth_method.');
        }

        $rawGrantTypes = (array) ($meta['grant_types'] ?? ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code']);

        foreach ($rawGrantTypes as $grant) {
            if (! is_string($grant)) {
                throw new InvalidArgumentException('grant_types must be an array of strings.');
            }
        }

        $grantTypes = array_values(array_intersect($rawGrantTypes, ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code']));

        if ($grantTypes === [] || (! in_array('authorization_code', $grantTypes, true) && ! in_array('urn:ietf:params:oauth:grant-type:device_code', $grantTypes, true))) {
            throw new InvalidArgumentException('grant_types must include authorization_code or urn:ietf:params:oauth:grant-type:device_code.');
        }
        $redirectUris = in_array('authorization_code', $grantTypes, true)
            ? $this->validatedRedirectUris($rawRedirectUris)
            : [];

        $tenantSlug = $meta['tenant_slug'] ?? null;

        if ($tenantSlug !== null && (! is_string($tenantSlug) || mb_strlen($tenantSlug) > 255)) {
            throw new InvalidArgumentException('tenant_slug must be a string of at most 255 characters.');
        }

        $clientId = $this->freshClientId();
        $secret = $method === 'none' ? null : bin2hex(random_bytes(24));

        $client = OAuthClient::query()->create([
            'client_id' => $clientId,
            'name' => $name !== '' ? $name : 'OAuth client',
            'secret_hash' => $secret === null ? null : $this->hashSecret($secret),
            'redirect_uris' => $redirectUris,
            'grant_types' => $grantTypes,
            'token_endpoint_auth_method' => $method,
            'is_first_party' => false,
            'tenant_slug' => $tenantSlug,
            'created_by' => isset($meta['created_by']) ? (int) $meta['created_by'] : null,
        ]);

        return ['client' => $client, 'secret' => $secret];
    }

    public function verifySecret(OAuthClient $client, ?string $secret): bool
    {
        if ($client->isPublic()) {
            return true;
        }

        $expected = (string) ($client->secret_hash ?? '');

        if ($expected === '') {
            return false;
        }

        return hash_equals($expected, $this->hashSecret((string) $secret));
    }

    public function redirectUriMatches(OAuthClient $client, string $uri): bool
    {
        // Validate the incoming value and every stored registration against the
        // current rules before comparing. A registration that predates a rule (or
        // was written outside this registry) is therefore never matched merely
        // because its string equals the request.
        try {
            $uri = $this->validatedRedirectUri($uri);
        } catch (InvalidArgumentException) {
            return false;
        }

        $registered = [];

        foreach ($client->redirectUris() as $candidate) {
            try {
                $registered[] = $this->validatedRedirectUri($candidate);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        if (in_array($uri, $registered, true)) {
            return true;
        }

        // Only a public client using a loopback redirect may ignore the port,
        // per RFC 8252 §7.3. Everything else must match exactly.
        if (! $client->isPublic() || ! $this->loopbackAllowed()) {
            return false;
        }

        if (! $this->isLoopback($uri)) {
            return false;
        }

        foreach ($registered as $candidate) {
            if ($this->isLoopback($candidate) && $this->normalizeLoopback($candidate) === $this->normalizeLoopback($uri)) {
                return true;
            }
        }

        return false;
    }

    public function hashSecret(string $secret): string
    {
        return hash_hmac('sha256', $secret, (string) config('app.key'));
    }

    /** @param  array<int, mixed>  $uris  @return list<string> */
    private function validatedRedirectUris(array $uris): array
    {
        $valid = [];

        foreach ($uris as $uri) {
            $valid[] = $this->validatedRedirectUri((string) $uri);
        }

        if ($valid === []) {
            throw new InvalidArgumentException('At least one redirect_uri is required.');
        }

        return $valid;
    }

    private function validatedRedirectUri(string $uri): string
    {
        if ($uri === '' || str_contains($uri, '*') || $this->hasForbiddenParts($uri)) {
            throw new InvalidArgumentException('Invalid redirect_uri.');
        }

        $parts = parse_url($uri);

        if (! is_array($parts)) {
            throw new InvalidArgumentException('Invalid redirect_uri.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme === 'https') {
            if (! $this->isValidHost($host)) {
                throw new InvalidArgumentException('A https redirect_uri needs a valid host.');
            }

            return $uri;
        }

        if ($scheme === 'http' && $this->isLoopbackHost($host) && $this->loopbackAllowed()) {
            return $uri;
        }

        throw new InvalidArgumentException('redirect_uri must be https (or http on loopback).');
    }

    private function configuredClient(string $clientId): ?OAuthClient
    {
        $configured = (array) config('cmf-agent.oauth.clients', []);
        $meta = $configured[$clientId] ?? null;

        if (! is_array($meta)) {
            return null;
        }

        // A statically configured client is held to the same URI rules as a
        // dynamic one: an invalid entry is refused, never silently trusted.
        try {
            $redirectUris = $this->validatedRedirectUris((array) ($meta['redirect_uris'] ?? []));
        } catch (InvalidArgumentException) {
            return null;
        }

        $secretHash = $meta['secret_hash'] ?? null;

        if (! is_string($secretHash) && isset($meta['secret']) && is_string($meta['secret']) && $meta['secret'] !== '') {
            $secretHash = $this->hashSecret($meta['secret']);
        }

        $client = new OAuthClient([
            'client_id' => $clientId,
            'name' => (string) ($meta['name'] ?? $clientId),
            'secret_hash' => is_string($secretHash) ? $secretHash : null,
            'redirect_uris' => $redirectUris,
            'grant_types' => array_values((array) ($meta['grant_types'] ?? ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code'])),
            'token_endpoint_auth_method' => (string) ($meta['token_endpoint_auth_method'] ?? 'client_secret_basic'),
            'is_first_party' => ($meta['is_first_party'] ?? false) === true,
            'tenant_slug' => $meta['tenant_slug'] ?? null,
        ]);

        $client->exists = false;

        return $client;
    }

    private function freshClientId(): string
    {
        do {
            $id = bin2hex(random_bytes(16));
        } while (OAuthClient::query()->where('client_id', $id)->exists());

        return $id;
    }

    private function hasForbiddenParts(string $uri): bool
    {
        if (str_contains($uri, '#')) {
            return true;
        }

        $parts = parse_url($uri);

        if (! is_array($parts)) {
            return true;
        }

        return isset($parts['user']) || isset($parts['pass']);
    }

    private function isValidHost(string $host): bool
    {
        if ($host === '' || str_contains($host, '*')) {
            return false;
        }

        return (bool) preg_match('/^(\[[0-9a-f:]+\]|[a-z0-9.\-]+)$/i', $host);
    }

    /** 统一读取 HTTP loopback 重定向开关（DCR/静态/存量/授权请求共用；关闭即全部拒绝 http 回环）。 */
    private function loopbackAllowed(): bool
    {
        return (bool) config('cmf-agent.oauth.allowed_loopback_redirects', true);
    }

    private function isLoopback(string $uri): bool
    {
        return $this->loopbackAllowed()
            && $this->isLoopbackHost($this->host($uri))
            && strtolower($this->scheme($uri)) === 'http';
    }

    private function isLoopbackHost(string $host): bool
    {
        return in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true);
    }

    private function host(string $uri): string
    {
        $parts = parse_url($uri);

        return strtolower((string) (is_array($parts) ? ($parts['host'] ?? '') : ''));
    }

    private function scheme(string $uri): string
    {
        $parts = parse_url($uri);

        return (string) (is_array($parts) ? ($parts['scheme'] ?? '') : '');
    }

    private function normalizeLoopback(string $uri): string
    {
        $parts = parse_url($uri);

        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$path.$query;
    }
}
