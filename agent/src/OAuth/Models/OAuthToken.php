<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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
    /**
     * Early upgrades could leave refresh_expires_at null on an already-issued
     * refresh row. The historical policy was 30 days, so use creation time as
     * the fallback instead of treating null as an unlimited lifetime.
     */
    public const LEGACY_REFRESH_TTL_DAYS = 30;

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

    public function effectiveRefreshExpiresAt(): ?CarbonInterface
    {
        if ($this->refresh_token_hash === null) {
            return null;
        }

        if ($this->refresh_expires_at !== null) {
            return $this->refresh_expires_at;
        }

        if ($this->created_at === null) {
            return now()->subSecond();
        }

        return $this->created_at->copy()->addDays(self::LEGACY_REFRESH_TTL_DAYS);
    }

    /**
     * @param  Builder<OAuthToken>  $query
     * @return Builder<OAuthToken>
     */
    public function scopeWhereRefreshUsable(Builder $query): Builder
    {
        $now = now();
        $legacyCutoff = $now->copy()->subDays(self::LEGACY_REFRESH_TTL_DAYS);

        return $query
            ->whereNull('revoked_at')
            ->whereNotNull('refresh_token_hash')
            ->where(function (Builder $expiry) use ($now, $legacyCutoff): void {
                $expiry
                    ->where(function (Builder $explicit) use ($now): void {
                        $explicit
                            ->whereNotNull('refresh_expires_at')
                            ->where('refresh_expires_at', '>', $now);
                    })
                    ->orWhere(function (Builder $legacy) use ($legacyCutoff): void {
                        $legacy
                            ->whereNull('refresh_expires_at')
                            ->whereNotNull('created_at')
                            ->where('created_at', '>', $legacyCutoff);
                    });
            });
    }
}
