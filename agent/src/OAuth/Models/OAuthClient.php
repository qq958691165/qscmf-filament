<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $client_id
 * @property string $name
 * @property string|null $secret_hash
 * @property array<int, string> $redirect_uris
 * @property array<int, string> $grant_types
 * @property string $token_endpoint_auth_method
 * @property bool $is_first_party
 * @property string|null $tenant_slug
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
final class OAuthClient extends Model
{
    protected $table = 'cmf_agent_oauth_clients';

    protected $guarded = [];

    protected $casts = [
        'redirect_uris' => 'array',
        'grant_types' => 'array',
        'is_first_party' => 'boolean',
        'revoked_at' => 'datetime',
    ];

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isPublic(): bool
    {
        return $this->token_endpoint_auth_method === 'none';
    }

    /** @return list<string> */
    public function redirectUris(): array
    {
        return array_values(array_filter((array) $this->redirect_uris, 'is_string'));
    }

    /** @return list<string> */
    public function grantTypes(): array
    {
        return array_values(array_filter((array) $this->grant_types, 'is_string'));
    }

    public function allowsGrant(string $grant): bool
    {
        $grants = $this->grantTypes();

        return $grants === [] || in_array($grant, $grants, true);
    }
}
