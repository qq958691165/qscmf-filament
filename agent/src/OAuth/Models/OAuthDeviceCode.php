<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * RFC 8628-style device authorization request. The user code is displayed in
 * the browser; the device code stays with the script and is only ever sent to
 * the token endpoint. Both are stored hashed.
 *
 * @property string $device_code_hash
 * @property string $user_code_hash
 * @property string $client_id
 * @property int|null $user_id
 * @property string|null $user_type
 * @property array<int, string> $scopes
 * @property array<int, string> $abilities
 * @property string|null $tenant_slug
 */
final class OAuthDeviceCode extends Model
{
    protected $table = 'cmf_agent_oauth_device_codes';

    protected $guarded = [];

    protected $casts = [
        'scopes' => 'array',
        'abilities' => 'array',
        'expires_at' => 'datetime',
        'last_polled_at' => 'datetime',
        'approved_at' => 'datetime',
        'denied_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];
}
