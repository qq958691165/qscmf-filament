<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * @property string $code_hash
 * @property string $client_id
 * @property int $user_id
 * @property string $user_type
 * @property string $redirect_uri
 * @property array<int, string> $scopes
 * @property array<int, string> $tools
 * @property array<int, string> $abilities
 * @property string $code_challenge
 * @property string $code_challenge_method
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $consumed_at
 * @property int|null $access_token_id
 */
final class OAuthAuthCode extends Model
{
    protected $table = 'cmf_agent_oauth_codes';

    protected $guarded = [];

    protected $casts = [
        'scopes' => 'array',
        'tools' => 'array',
        'abilities' => 'array',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
    ];

    public function user(): MorphTo
    {
        return $this->morphTo('user', 'user_type', 'user_id');
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
