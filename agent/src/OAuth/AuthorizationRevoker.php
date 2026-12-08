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
 * Every mutation therefore takes the SAME first lock (the chain row), then the
 * OAuth token rows, then the backing PATs. refresh() acquires them in this same
 * order, so a rotation and a revocation serialise instead of deadlocking.
 *
 * Two entry points are deliberately distinct:
 *  - revokeChain()/revokeAccessTokenId(): the *internal* paths used by replay
 *    detection and refresh rotation. They delete the backing PAT through a
 *    scoped re-entrancy guard (deletePat()) that suppresses ONLY this package's
 *    deleting listener while every host observer / audit event still fires.
 *  - revokeChainForDeletedPat(): the *external* path invoked by the Sanctum
 *    deleting listener when a PAT is removed directly. It ends the whole chain
 *    so a rotated refresh token cannot resurrect access.
 *
 * Mass / quiet deletes bypass Eloquent model events entirely, so the listener
 * never fires for them; refresh() independently verifies the backing PAT still
 * exists and belongs to the same principal, which covers that case.
 */
final class AuthorizationRevoker
{
    /**
     * 仅抑制本模块的 deleting/deleted 监听器，保留宿主全部 observer / 审计事件。
     *
     * 内部撤销/轮换删除底层 PAT 时，若再触发本模块监听器会递归撤销整条链；用这个
     * 进程内计数做“显式重入标记”，而不是绕过 Eloquent 事件。
     */
    private static int $suppressDeletingListener = 0;

    public static function suppressesDeletingListener(): bool
    {
        return self::$suppressDeletingListener > 0;
    }

    /** Revoke every token issued under one authorization chain (all rotations). */
    public function revokeChain(?string $chainId): void
    {
        if ($chainId === null || trim($chainId) === '') {
            return;
        }

        DB::transaction(function () use ($chainId): void {
            // 1. Lock the stable chain row first — the same first lock refresh() and
            //    replay detection take, so all mutations on a chain serialise.
            $chain = OAuthChain::query()->where('chain_id', $chainId)->lockForUpdate()->first();

            if ($chain instanceof OAuthChain && ! $chain->isRevoked()) {
                $chain->forceFill(['revoked_at' => now()])->save();
            }

            // 2. Lock every token row of this chain.
            $rows = OAuthToken::query()->where('chain_id', $chainId)->lockForUpdate()->get();

            foreach ($rows as $row) {
                if (! $row instanceof OAuthToken) {
                    continue;
                }

                // 3. Delete the backing PAT through the dedicated event-free path so
                //    this controlled revocation cannot recurse through the listener.
                $this->deletePat($row->access_token_id);

                if (! $row->isRevoked()) {
                    $row->forceFill(['revoked_at' => now()])->save();
                }
            }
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

        self::$suppressDeletingListener++;

        try {
            if ($pat->delete() === false) {
                throw new RuntimeException('删除底层访问令牌被宿主观察者拒绝，已中止撤销。');
            }
        } finally {
            self::$suppressDeletingListener--;
        }
    }
}
