<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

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

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
