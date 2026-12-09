<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Laravel\Sanctum\PersonalAccessToken;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthChain;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;

/**
 * The single place that ends an authorization chain.
 *
 * Access tokens are ordinary Sanctum personal access tokens, so "revoking" an
 * OAuth grant really means three coordinated rows: the chain row, every OAuth
 * token row issued under it (initial grant + rotations), and the backing
 * personal access tokens. Doing this from several call sites with slightly
 * different orderings is what let a rotation, a replay and a direct PAT delete
 * deadlock or resurrect each other.
 *
 * Transactional external deletes pre-lock the chain row before the PAT delete;
 * autocommit deletes finish the DELETE statement before `deleted` takes the chain.
 * Internal mutation and refresh() take the chain row first, so overlapping
 * transactions serialise instead of deadlocking.
 *
 * Two entry points are deliberately distinct:
 *  - revokeChain()/revokeAccessTokenId(): the *internal* paths used by replay
 *    detection and refresh rotation. They delete the backing PAT through a
 *    scoped re-entrancy guard (deletePat()) that suppresses ONLY this package's
 *    deleted listener while every host observer / audit event still fires.
 *  - revokeChainForDeletedPat(): the *external* path invoked by the Sanctum
 *    deleted listener when a PAT is removed directly. It ends the whole chain
 *    so a rotated refresh token cannot resurrect access.
 *
 * Mass / quiet deletes bypass Eloquent model events entirely, so the listener
 * never fires for them; refresh() independently verifies the backing PAT still
 * exists and belongs to the same principal, which covers that case.
 *
 * Contract: this package guarantees the lock order only for its own rows
 * (chain -> token rows -> PAT). A host observer registered on the same model
 * events must not acquire a conflicting lock on cmf_agent_oauth_chains/tokens
 * before this package's deleting listener; such a host-owned cycle is outside
 * this package's guarantee and must be ordered by the host.
 */
final class AuthorizationRevoker
{
    /** @var array<string, int> Exact internal deletion targets, nested calls reference-counted. */
    private static array $internalDeletes = [];

    /** @var null|\Closure(PersonalAccessToken): void */
    public static ?\Closure $prelockTestHook = null;

    private static function target(PersonalAccessToken $token): string
    {
        return $token->getConnection()->getName().'|'.$token->getTable().'|'.(string) $token->getKey();
    }

    public static function suppressesDeletingListener(PersonalAccessToken $token): bool
    {
        return isset(self::$internalDeletes[self::target($token)]);
    }

    /**
     * Pre-lock only inside an existing transaction (including deleteOrFail's transaction).
     * No cross-event transaction is created: veto/exception leaves no package-owned transaction.
     * Without an outer transaction, DELETE releases its statement locks before `deleted` runs.
     */
    public function prelockForDeletingPat(PersonalAccessToken $token): void
    {
        $connection = $token->getConnection();
        $chainModel = new OAuthChain;
        $rowModel = new OAuthToken;

        if ($connection !== $chainModel->getConnection() || $connection !== $rowModel->getConnection()) {
            throw new RuntimeException('PAT 与 OAuth 授权必须使用同一数据库连接。');
        }

        if ($connection->transactionLevel() === 0) {
            return;
        }

        if (self::$prelockTestHook !== null) {
            (self::$prelockTestHook)($token);
        }

        // Mapping is append-only for this PAT: rotation creates a NEW PAT/OAuth row;
        // it never moves an existing PAT to a different chain. Re-read chain state under lock.
        $ids = OAuthToken::query()->where('access_token_id', $token->getKey())
            ->pluck('chain_id')->filter()->unique()->sort()->values();

        foreach ($ids as $id) {
            OAuthChain::query()->where('chain_id', $id)->lockForUpdate()->first();
        }
    }

    /**
     * Revoke one chain selected by its local row id AND its exact morph owner.
     * Locking the owner-scoped row before delegating to revokeChain keeps a
     * forged/cross-owner id from reaching the chain, and serialises duplicate
     * clicks so only one reports the active -> revoked transition.
     *
     * @return array{chain: OAuthChain, transitioned: bool}|null
     */
    public function revokeOwnedChain(int $chainRowId, Model $owner): ?array
    {
        return DB::transaction(function () use ($chainRowId, $owner): ?array {
            $chain = OAuthChain::query()
                ->whereKey($chainRowId)
                ->forMorphOwner($owner)
                ->lockForUpdate()
                ->first();

            if (! $chain instanceof OAuthChain) {
                return null;
            }

            $transitioned = $this->revokeChain($chain->chain_id);
            $chain->refresh();

            return ['chain' => $chain, 'transitioned' => $transitioned];
        }, 3);
    }

    /**
     * Revoke every token issued under one authorization chain (all rotations).
     * The boolean says whether this call made the one-way active -> revoked
     * transition, which lets callers emit a single idempotent audit event.
     */
    public function revokeChain(?string $chainId): bool
    {
        if ($chainId === null || trim($chainId) === '') {
            return false;
        }

        return DB::transaction(function () use ($chainId): bool {
            // 1. Lock the stable chain row first — the same first lock refresh() and
            //    replay detection take, so all mutations on a chain serialise.
            $chain = OAuthChain::query()->where('chain_id', $chainId)->lockForUpdate()->first();
            $transitioned = $chain instanceof OAuthChain && ! $chain->isRevoked();

            if ($transitioned) {
                $chain->forceFill(['revoked_at' => now()])->save();
            }

            // 2. Lock every token row of this chain.
            $rows = OAuthToken::query()->where('chain_id', $chainId)->lockForUpdate()->get();

            foreach ($rows as $row) {
                if (! $row instanceof OAuthToken) {
                    continue;
                }

                // 3. Delete the backing PAT through the model-event path with exact-target suppression so
                //    this controlled revocation cannot recurse through the listener.
                $this->deletePat($row->access_token_id);

                if (! $row->isRevoked()) {
                    $row->forceFill(['revoked_at' => now()])->save();
                }
            }

            return $transitioned;
        }, 3);
    }

    /**
     * Internal rotation helper: delete one access PAT and mark the OAuth row that
     * backed it revoked, WITHOUT touching the rest of the chain — the caller is
     * minting a fresh access token for the same authorization.
     */
    public function revokeAccessTokenId(?int $accessTokenId): void
    {
        if ($accessTokenId === null) {
            return;
        }

        $this->deletePat($accessTokenId);

        OAuthToken::query()
            ->where('access_token_id', $accessTokenId)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /**
     * External path: a backing personal access token is being deleted directly
     * (agent access page, manual call, programmatic single delete). End every
     * chain that PAT backs so its refresh token cannot resurrect access.
     */
    public function revokeChainForDeletedPat(PersonalAccessToken $token): void
    {
        $chainIds = OAuthToken::query()
            ->where('access_token_id', (int) $token->getKey())
            ->pluck('chain_id')
            ->filter(static fn ($id): bool => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();

        foreach ($chainIds as $chainId) {
            $this->revokeChain((string) $chainId);
        }
    }

    /**
     * Delete a personal access token through the model so host observers / audit
     * events still fire, while suppressing ONLY this package's listener via the
     * re-entrancy guard. A refused delete (false) aborts the revocation instead of
     * silently leaving a live refresh chain behind a removed access token.
     */
    private function deletePat(?int $accessTokenId): void
    {
        if ($accessTokenId === null) {
            return;
        }

        $pat = PersonalAccessToken::query()->find($accessTokenId);

        if (! $pat instanceof PersonalAccessToken) {
            return;
        }

        $target = self::target($pat);
        self::$internalDeletes[$target] = (self::$internalDeletes[$target] ?? 0) + 1;

        try {
            if ($pat->delete() === false) {
                throw new RuntimeException('删除底层访问令牌被宿主观察者拒绝，已中止撤销。');
            }
        } finally {
            if (--self::$internalDeletes[$target] === 0) {
                unset(self::$internalDeletes[$target]);
            }
        }
    }
}
