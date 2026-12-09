<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @property string $client_id
 * @property int $user_id
 * @property string $user_type
 * @property int|null $access_token_id
 * @property string|null $refresh_token_hash
 * @property array<int, string> $scopes
 * @property array<int, string> $tools
 * @property array<int, string> $abilities
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $refresh_expires_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
final class OAuthToken extends Model
{
    protected $table = 'cmf_agent_oauth_tokens';

    protected $guarded = [];

    protected $casts = [
        'scopes' => 'array',
        'tools' => 'array',
        'abilities' => 'array',
        'expires_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user(): MorphTo
    {
        return $this->morphTo('user', 'user_type', 'user_id');
    }

    public function accessToken(): BelongsTo
    {
        return $this->belongsTo(PersonalAccessToken::class, 'access_token_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
