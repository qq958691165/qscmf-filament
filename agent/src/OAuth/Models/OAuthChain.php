<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row per authorization (one consent grant). It is the stable record that
 * refresh, replay and revocation all lock first, so mutations on the same
 * authorization serialise instead of deadlocking on each other's token rows.
 *
 * @property string $chain_id
 * @property string $client_id
 * @property int $user_id
 * @property string $user_type
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
final class OAuthChain extends Model
{
    protected $table = 'cmf_agent_oauth_chains';

    protected $guarded = [];

    protected $casts = [
        'revoked_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(OAuthClient::class, 'client_id', 'client_id');
    }

    public function authorizationCodes(): HasMany
    {
        return $this->hasMany(OAuthAuthCode::class, 'chain_id', 'chain_id');
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(OAuthToken::class, 'chain_id', 'chain_id');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /**
     * Force a case-sensitive morph-type comparison even when MySQL's default
     * column collation is case-insensitive.
     *
     * @param  Builder<OAuthChain>  $query
     * @return Builder<OAuthChain>
     */
    public function scopeForMorphOwner(Builder $query, Model $owner): Builder
    {
        $grammar = $query->getQuery()->getGrammar();
        $typeColumn = $query->qualifyColumn('user_type');
        $wrappedType = $grammar->wrap($typeColumn);

        match ($query->getModel()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => $query->whereRaw('BINARY '.$wrappedType.' = ?', [$owner->getMorphClass()]),
            'sqlite' => $query->whereRaw($wrappedType.' COLLATE BINARY = ?', [$owner->getMorphClass()]),
            default => $query->where($typeColumn, $owner->getMorphClass()),
        };

        return $query->where($query->qualifyColumn('user_id'), $owner->getKey());
    }
}
