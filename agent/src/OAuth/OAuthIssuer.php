<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\OAuth;

use Filament\Models\Contracts\HasTenants;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthAuthCode;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthChain;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthDeviceCode;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use RuntimeException;

/**
 * Mints and renews OAuth tokens. Access tokens are ordinary Sanctum personal
 * access tokens (so the existing MCP authorization middleware keeps working
 * unchanged); refresh tokens are stored hashed with single-use rotation and
 * reuse detection.
 *
 * Every authorization owns a stable chain_id. The code, and every access /
 * refresh token issued from it (including after rotations), carry that id, so
 * a replay can revoke exactly that one authorization's live tokens instead of
 * guessing by (client, user) and collaterally revoking unrelated grants.
 *
 * Authorization names a client and a person. Tool eligibility is never
 * snapshotted: the MCP catalog checks the current user, tenant and role on
 * every list, schema lookup and call. The token therefore carries no
 * read/write grant and no tool list: `read` and `write` are still accepted in
 * the `scope` parameter for protocol compatibility with existing clients, but
 * they are not written into the token and never widen or narrow anything.
 */
final class OAuthIssuer
{
    /**
     * Scopes accepted by the protocol. `read` and `write` are legacy names: they
     * are parsed so old clients keep working, but they grant nothing on their own.
     *
     * @var list<string>
     */
    public const SCOPES = ['read', 'write', 'offline_access', 'tools'];

    private const OFFLINE_ACCESS_ABILITY = 'offline_access';

    /** Internal code markers are never promoted into an access token. */
    private const CONFIRMED_REFRESH_PREFIX = 'confirmed_refresh:';

    public function __construct(private readonly ?AuthorizationRevoker $revoker = null) {}

    public function startDeviceAuthorization(OAuthClient $client, array $scopes, ?string $tenantSlug = null): array
    {
        $scopes = $this->normalizeScopes(implode(' ', $scopes));
        $abilities = $this->abilitiesFor($scopes, [], $tenantSlug);
        if ($this->willIssueRefreshToken($scopes, $client)) {
            $abilities[] = self::OFFLINE_ACCESS_ABILITY;
            $abilities[] = self::CONFIRMED_REFRESH_PREFIX.$this->refreshTokenTtlDays();
        }
        $deviceCode = Pkce::random(32);
        $lifetime = max(60, (int) config('cmf-agent.oauth.device_code_ttl_seconds', 600));
        $userCode = $this->storeDeviceCode($client, $scopes, $abilities, $tenantSlug, $deviceCode, $lifetime);

        return [
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'expires_in' => $lifetime,
            'interval' => max(1, (int) config('cmf-agent.oauth.device_poll_interval_seconds', 5)),
        ];
    }

    /**
     * 用户码全局唯一：碰撞时重新生成再插入，而不是把第二条授权写成同一个码。
     *
     * @param  array<int, string>  $scopes
     * @param  list<string>  $abilities
     */
    private function storeDeviceCode(
        OAuthClient $client,
        array $scopes,
        array $abilities,
        ?string $tenantSlug,
        string $deviceCode,
        int $lifetime,
    ): string {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $userCode = strtoupper(self::freshUserCode());

            try {
                OAuthDeviceCode::query()->create([
                    'device_code_hash' => hash('sha256', $deviceCode),
                    'user_code_hash' => hash('sha256', $userCode),
                    'client_id' => $client->client_id,
                    'scopes' => array_values($scopes),
                    'abilities' => $abilities,
                    'tenant_slug' => $tenantSlug,
                    'expires_at' => now()->addSeconds($lifetime),
                ]);

                return $userCode;
            } catch (QueryException $exception) {
                // 唯一约束撞车：换一个用户码重试。其它错误（例如设备码重复）照常抛出。
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException('Could not allocate a unique device confirmation code.');
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $state = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        // SQLite / PostgreSQL 用 SQLSTATE 23505 或消息里的 UNIQUE；MySQL 是 23000 + 1062。
        return in_array($state, ['23505', '23000'], true)
            || $driverCode === 1062
            || str_contains(strtoupper($exception->getMessage()), 'UNIQUE');
    }

    public function findDeviceCode(string $deviceCode): ?OAuthDeviceCode
    {
        return OAuthDeviceCode::query()->where('device_code_hash', hash('sha256', $deviceCode))->first();
    }

    public function findUserCode(string $userCode): ?OAuthDeviceCode
    {
        return OAuthDeviceCode::query()
            ->where('user_code_hash', hash('sha256', strtoupper(trim($userCode))))
            ->first();
    }

    /**
     * 设备码轮询状态。RFC 8628 §3.5：轮询比 interval 更快时返回 slow_down，客户端必须
     * 把间隔再加 5 秒。last_polled_at 记录的是"真正生效"的上一次轮询（只有正常轮询才写，
     * slow_down 自身不刷新它，否则客户端不停超速轮询会让它永远追不上）。
     */
    public function devicePollStatus(OAuthDeviceCode $row): array
    {
        $interval = max(1, (int) config('cmf-agent.oauth.device_poll_interval_seconds', 5));
        $status = $this->deviceRowStatus($row);

        if ($status !== 'authorization_pending') {
            return ['status' => $status, 'interval' => $interval];
        }

        $lastPolledAt = $row->last_polled_at;
        if ($lastPolledAt !== null && abs(now()->getTimestamp() - $lastPolledAt->getTimestamp()) < $interval) {
            return ['status' => 'slow_down', 'interval' => $interval + 5];
        }

        $row->last_polled_at = now();
        $row->save();

        return ['status' => 'authorization_pending', 'interval' => $interval];
    }

    /**
     * 设备码状态本身（不做限速）：兑换也必须用这一份，避免把轮询限速误用到兑换上。
     */
    public function deviceRowStatus(OAuthDeviceCode $row): string
    {
        if ($row->denied_at !== null) {
            return 'access_denied';
        }
        if ($row->expires_at?->isPast()) {
            return 'expired_token';
        }
        if ($row->user_id === null || $row->approved_at === null) {
            return 'authorization_pending';
        }
        if ($row->consumed_at !== null) {
            return 'expired_token';
        }

        return 'authorized';
    }

    /**
     * 设备审批：与网页授权（AuthorizeController）同一套门禁在调用方先做过（令牌页开关、
     * Manage:AgentToken、面板支持、租户归属），这里再做一次与用户无关的确定性校验。
     *
     * 同一个人重复审批是幂等的（页面刷新/双击），但已经换成别人审批、已拒绝、已兑换或
     * 已过期的码一律拒绝——否则第二个人的审批会覆盖第一个人的授权主体。
     */
    public function approveDeviceCode(OAuthDeviceCode $row, Model $user): void
    {
        if ($row->expires_at?->isPast() || $row->denied_at !== null || $row->consumed_at !== null) {
            throw new OAuthException('expired_token', 'This confirmation code can no longer be approved.');
        }
        if ($row->approved_at !== null) {
            if ($row->user_type === $user->getMorphClass() && (string) $row->user_id === (string) $user->getKey()) {
                return;
            }
            throw new OAuthException('access_denied', 'This confirmation code has already been approved by someone else.');
        }
        $row->user_id = $user->getKey();
        $row->user_type = $user->getMorphClass();
        $row->approved_at = now();
        $row->save();
    }

    public function denyDeviceCode(OAuthDeviceCode $row): void
    {
        if ($row->consumed_at !== null) {
            return;
        }
        $row->denied_at = now();
        $row->save();
    }

    /**
     * 租户归属校验：与网页授权（AuthorizeController::establishTenantContext）同一套判定——
     * 设备码记下的 tenant_slug 必须非空，且审批人/兑换时的本人此刻能访问该租户。
     *
     * 审批（DeviceController）与兑换（exchangeDeviceCode）都调用它：审批之后租户成员关系
     * 仍可能被收回，令牌不能在已失去访问权的工作区里落地。
     *
     * @param  callable(string): (\Illuminate\Database\Eloquent\Model|null)  $resolveTenant  按 slug 取租户模型
     *
     * @throws OAuthException
     */
    public function assertDeviceTenantAccess(OAuthDeviceCode $row, Model $user, callable $resolveTenant): void
    {
        $slug = $row->tenant_slug;

        if (! is_string($slug) || trim($slug) === '') {
            throw new OAuthException('access_denied', 'This client is not bound to a workspace.');
        }

        $tenant = $resolveTenant(trim($slug));

        if (! $tenant instanceof Model) {
            throw new OAuthException('access_denied', 'The workspace for this authorization could not be determined.');
        }

        if (! $user instanceof HasTenants || ! $user->canAccessTenant($tenant)) {
            throw new OAuthException('access_denied', 'You may not access that workspace.');
        }
    }

    public function exchangeDeviceCode(OAuthClient $client, string $deviceCode, array $scopes, ?callable $resolveTenant = null): array
    {
        $hash = hash('sha256', $deviceCode);
        try {
            return DB::transaction(function () use ($client, $hash, $scopes, $resolveTenant): array {
                $row = OAuthDeviceCode::query()->where('device_code_hash', $hash)->lockForUpdate()->first();
                if ($row === null || $row->client_id !== $client->client_id || $row->consumed_at !== null) {
                    throw new OAuthException('invalid_grant', 'The device code is invalid or has already been used.');
                }
                $status = $this->deviceRowStatus($row);
                if ($status === 'access_denied') {
                    throw new OAuthException('access_denied', 'The user denied this device authorization.');
                }
                if ($status === 'expired_token') {
                    throw new OAuthException('expired_token', 'The device code has expired.');
                }
                if ($status !== 'authorized') {
                    throw new OAuthException('authorization_pending', 'The user has not approved the device yet.');
                }
                $userClass = (string) $row->user_type;
                $user = $userClass !== '' && class_exists($userClass)
                    ? $userClass::query()->whereKey($row->user_id)->first()
                    : null;
                if (! $user instanceof Model) {
                    throw new OAuthException('invalid_grant', 'The authorizing user is no longer available.');
                }
                if ($resolveTenant !== null) {
                    $this->assertDeviceTenantAccess($row, $user, $resolveTenant);
                }
                $row->consumed_at = now();
                $row->save();
                $chainId = $this->freshChainId();
                OAuthChain::query()->create([
                    'chain_id' => $chainId,
                    'client_id' => $client->client_id,
                    'user_id' => $user->getKey(),
                    'user_type' => $user->getMorphClass(),
                ]);
                $confirmedTtl = null;
                $abilities = [];
                foreach ((array) ($row->abilities ?? []) as $ability) {
                    if (! is_string($ability)) { continue; }
                    if (str_starts_with($ability, self::CONFIRMED_REFRESH_PREFIX)) {
                        $confirmedTtl = (int) substr($ability, strlen(self::CONFIRMED_REFRESH_PREFIX));
                        continue;
                    }
                    $abilities[] = $ability;
                }
                if ($confirmedTtl !== null && $confirmedTtl !== $this->refreshTokenTtlDays()) {
                    throw new ConfirmedRefreshPolicyChanged('');
                }
                if ($this->willIssueRefreshToken($scopes, $client) && ! in_array(self::OFFLINE_ACCESS_ABILITY, $abilities, true)) {
                    $abilities[] = self::OFFLINE_ACCESS_ABILITY;
                }
                $result = $this->issueTokenFor(
                    $user,
                    $client->client_id,
                    (string) $client->name,
                    (array) ($row->scopes ?? $scopes),
                    [],
                    $abilities,
                    $chainId,
                    false,
                    $client->allowsGrant('refresh_token'),
                );
                $this->log('device_token', $client->client_id, (int) $user->getKey(), ['chain_id' => $chainId]);
                return $result;
            });
        } catch (ConfirmedRefreshPolicyChanged) {
            // Match authorization-code exchange: a drifted promise is a hard
            // failure, and restoring config cannot make the same code usable.
            OAuthDeviceCode::query()
                ->where('device_code_hash', $hash)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            $this->log('reuse_detected', $client->client_id, null, ['reason' => 'device_refresh_policy_changed']);
            throw new OAuthException('invalid_grant', 'The confirmed refresh lifetime changed before the device code was exchanged.');
        }
    }

    public static function freshUserCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            if ($i === 4) {
                $code .= '-';
            }
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $code;
    }

    /**
     * Resolve the chain revoker (constructor injection in production; container
     * lookup when this class is instantiated without one, e.g. by some tests).
     */
    private function revoker(): AuthorizationRevoker
    {
        return $this->revoker ?? app(AuthorizationRevoker::class);
    }

    /**
     * @param  array<int, string>  $scopes
     * @param  array<int, string>  $tools
     * @param  bool  $willIssueRefreshToken  the decision rendered by the consent screen
     * @param  int  $refreshTtlDays  the lifetime rendered by the consent screen
     * @return array{code: string, model: OAuthAuthCode}
     */
    public function issueCode(
        Model $user,
        OAuthClient $client,
        string $redirectUri,
        array $scopes,
        array $tools,
        string $codeChallenge,
        ?string $tenantSlug = null,
        bool $willIssueRefreshToken = false,
        int $refreshTtlDays = 1,
    ): array
    {
        $code = Pkce::random(32);
        $abilities = $this->abilitiesFor($scopes, $tools, $tenantSlug);

        if ($willIssueRefreshToken) {
            $abilities[] = self::OFFLINE_ACCESS_ABILITY;
            $abilities[] = self::CONFIRMED_REFRESH_PREFIX.max(1, $refreshTtlDays);
        }

        $chainId = $this->freshChainId();

        OAuthChain::query()->create([
            'chain_id' => $chainId,
            'client_id' => $client->client_id,
            'user_id' => $user->getKey(),
            'user_type' => $user->getMorphClass(),
        ]);

        $model = OAuthAuthCode::query()->create([
            'code_hash' => hash('sha256', $code),
            'client_id' => $client->client_id,
            'user_id' => $user->getKey(),
            'user_type' => $user->getMorphClass(),
            'redirect_uri' => $redirectUri,
            'scopes' => array_values($scopes),
            'tools' => array_values($tools),
            'abilities' => $abilities,
            'chain_id' => $chainId,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'expires_at' => now()->addSeconds((int) config('cmf-agent.oauth.code_ttl_seconds', 300)),
        ]);

        $this->log('authorize', $client->client_id, (int) $user->getKey(), ['scopes' => $scopes, 'tools' => $tools]);

        return ['code' => $code, 'model' => $model];
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>, token: OAuthToken}
     */
    public function exchangeCode(
        string $clientId,
        string $clientName,
        string $code,
        string $redirectUri,
        string $verifier,
        bool $refreshGrantAllowed = false,
    ): array
    {
        $hash = hash('sha256', $code);

        try {
            return DB::transaction(function () use ($clientId, $clientName, $hash, $redirectUri, $verifier, $refreshGrantAllowed): array {
                /** @var OAuthAuthCode|null $row */
                $row = OAuthAuthCode::query()->where('code_hash', $hash)->lockForUpdate()->first();

                if (! $row instanceof OAuthAuthCode) {
                    throw new OAuthException('invalid_grant', 'Authorization code is invalid.');
                }

                // Verify the code belongs to this client / redirect before anything else,
                // so a targeted replay cannot revoke another client's chain.
                if ($row->client_id !== $clientId) {
                    throw new OAuthException('invalid_grant', 'Authorization code was issued to another client.');
                }

                if ($row->redirect_uri !== $redirectUri) {
                    throw new OAuthException('invalid_grant', 'redirect_uri does not match the authorization request.');
                }

                if ($row->isConsumed()) {
                    throw new CodeReplay($row->chain_id);
                }

                if ($row->isExpired()) {
                    throw new OAuthException('invalid_grant', 'Authorization code has expired.');
                }

                if (! Pkce::verify($verifier, (string) $row->code_challenge)) {
                    throw new OAuthException('invalid_grant', 'PKCE verification failed.');
                }

                $user = $row->user;

                if (! $user instanceof Model
                    || (string) $user->getMorphClass() !== (string) $row->user_type
                    || (string) $user->getKey() !== (string) $row->user_id) {
                    throw new OAuthException('invalid_grant', 'Authorization code has no user.');
                }

                // Validate the confirmed refresh promise while the code row is
                // locked. A drift is a hard failure, so the consumed code cannot
                // be replayed after configuration is restored.
                $confirmedTtl = null;
                $codeAbilities = [];

                foreach ((array) $row->abilities as $ability) {
                    if (! is_string($ability)) {
                        continue;
                    }

                    if (str_starts_with($ability, self::CONFIRMED_REFRESH_PREFIX)) {
                        $confirmedTtl = (int) substr($ability, strlen(self::CONFIRMED_REFRESH_PREFIX));
                        continue;
                    }

                    $codeAbilities[] = $ability;
                }

                if ($confirmedTtl !== null && $confirmedTtl !== $this->refreshTokenTtlDays()) {
                    throw new ConfirmedRefreshPolicyChanged((string) $row->chain_id);
                }

                $row->forceFill(['consumed_at' => now()])->save();

                $issued = $this->issueTokenFor(
                    $user,
                    $clientId,
                    $clientName,
                    (array) $row->scopes,
                    (array) $row->tools,
                    $codeAbilities,
                    $row->chain_id,
                    refreshGrantAllowed: $refreshGrantAllowed,
                );
                $row->forceFill(['access_token_id' => $issued['token']->access_token_id])->save();

                return $issued;
            });
        } catch (CodeReplay $replay) {
            // RFC 6749 §4.1.2: a replayed code revokes the token already issued from it.
            if ($replay->chainId !== null) {
                $this->revokeChain($replay->chainId);
            }

            $this->log('reuse_detected', $clientId, null, ['reason' => 'authorization_code_replay']);

            throw new OAuthException('invalid_grant', 'Authorization code has already been used.');
        } catch (ConfirmedRefreshPolicyChanged $changed) {
            // Commit revocation after the exchange transaction unwinds, like the
            // refresh replay path, so rollback cannot restore the denied chain.
            $this->revokeChain($changed->chainId);

            OAuthAuthCode::query()
                ->where('chain_id', $changed->chainId)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            $this->log('reuse_detected', $clientId, null, ['reason' => 'confirmed_refresh_policy_changed']);

            throw new OAuthException('invalid_grant', 'The confirmed refresh lifetime changed before the code was exchanged.');
        }
    }

    /**
     * @return array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>, token: OAuthToken}
     */
    public function refresh(string $clientId, string $clientName, string $refreshToken): array
    {
        $hash = hash('sha256', $refreshToken);

        try {
            return DB::transaction(function () use ($clientId, $clientName, $hash): array {
                // A lock-free read only to learn which authorization chain this token
                // belongs to. The chain row is the single stable record every mutation
                // on this authorization locks first, so rotations, replays and
                // revocations serialise instead of deadlocking on each other's rows.
                $probe = OAuthToken::query()->where('refresh_token_hash', $hash)->first();

                if (! $probe instanceof OAuthToken) {
                    throw new OAuthException('invalid_grant', 'Refresh token is invalid.');
                }

                // Check ownership before treating a reused hash as a compromise, so an
                // attacker replaying another client's token cannot revoke that chain.
                if ($probe->client_id !== $clientId) {
                    throw new OAuthException('invalid_grant', 'Refresh token was issued to another client.');
                }

                $chain = $this->lockChain($probe->chain_id);

                if ($chain === null) {
                    // A token carrying a chain id with no chain row cannot be locked, so a
                    // rotation could not be serialised against revocation. Refuse rather
                    // than silently rotating outside the lock.
                    throw new OAuthException('invalid_grant', 'Refresh token is not bound to an authorization chain.');
                }

                // A revoked chain has already been ended (external RFC 7009 revoke, replay
                // detection, or a backing PAT that disappeared). Never rotate a dead grant.
                if ($chain->isRevoked()) {
                    throw new RefreshInvalidGrant((string) $probe->chain_id, false);
                }

                // Re-read the token now that the chain is locked, so a concurrent rotation
                // that committed while we were acquiring the lock is observed as revoked.
                /** @var OAuthToken|null $row */
                $row = OAuthToken::query()->where('refresh_token_hash', $hash)->lockForUpdate()->first();

                if (! $row instanceof OAuthToken) {
                    throw new OAuthException('invalid_grant', 'Refresh token is invalid.');
                }

                if ($row->isRevoked()) {
                    // Reuse of a rotated refresh token: this whole chain is compromised. The
                    // actual revocation must happen after this transaction unwinds (a thrown
                    // exception rolls back), so hand it to the outer catch.
                    throw new RefreshReuse((string) $row->chain_id);
                }

                $refreshExpiresAt = $row->effectiveRefreshExpiresAt();

                if ($refreshExpiresAt === null || $refreshExpiresAt->isPast()) {
                    throw new OAuthException('invalid_grant', 'Refresh token has expired.');
                }

                $user = $row->user;

                if (! $user instanceof Model
                    || (string) $user->getMorphClass() !== (string) $row->user_type
                    || (string) $user->getKey() !== (string) $row->user_id) {
                    throw new OAuthException('invalid_grant', 'Refresh token has no user.');
                }

                // The access PAT backing this refresh row must still exist and belong to the
                // same principal. A completed mass/quiet delete of personal_access_tokens
                // never fires the Sanctum "deleting" event, so without this check a deleted
                // access token would still rotate into a fresh, working grant.
                if (! $this->backingPatIsValid($row)) {
                    throw new RefreshInvalidGrant((string) $row->chain_id, true);
                }

                $scopes = (array) $row->scopes;
                $tools = (array) $row->tools;
                $split = self::splitInternalAbilities((array) $row->abilities);

                if ($split['confirmedTtl'] !== null && $split['confirmedTtl'] !== $this->refreshTokenTtlDays()) {
                    throw new ConfirmedRefreshPolicyChanged((string) $row->chain_id);
                }

                $abilities = $split['abilities'];

                // Rotate: revoke the previous access token and mark the row consumed.
                $this->revoker()->revokeAccessTokenId($row->access_token_id);
                $row->forceFill(['revoked_at' => now()])->save();

                return $this->issueTokenFor(
                    $user,
                    $clientId,
                    $clientName,
                    $scopes,
                    $tools,
                    $abilities,
                    (string) $row->chain_id,
                    refreshGrantAlreadyPresent: true,
                );
            }, 3);
        } catch (ConfirmedRefreshPolicyChanged $changed) {
            // A legacy row that carried the internal confirmed lifetime is a
            // dead grant once the configured lifetime drifts: end the chain
            // outside the rolled-back transaction so it cannot be revived.
            $this->revoker()->revokeChain($changed->chainId);

            $this->log('reuse_detected', $clientId, null, ['reason' => 'refresh_policy_changed']);

            throw new OAuthException('invalid_grant', 'The confirmed refresh lifetime changed for this authorization.');
        } catch (RefreshInvalidGrant $invalid) {
            // Ending the chain happens in its own committed transaction AFTER this read
            // transaction has unwound — never "update then throw", which would roll the
            // revocation back. A still-valid chain is left alone (revokeChain=false).
            if ($invalid->revokeChain) {
                $this->revoker()->revokeChain($invalid->chainId);
            }

            $this->log('reuse_detected', $clientId, null, [
                'reason' => 'refresh_token_unusable',
                'revoked' => $invalid->revokeChain ? 'yes' : 'no',
            ]);

            throw new OAuthException('invalid_grant', 'Refresh token is no longer valid.');
        } catch (RefreshReuse $reuse) {
            // Committed outside the rolled-back transaction.
            $this->revoker()->revokeChain($reuse->chainId);
            $this->log('reuse_detected', $clientId, null, ['reason' => 'refresh_token_reuse']);

            throw new OAuthException('invalid_grant', 'Refresh token has already been used.');
        } catch (\PDOException $exception) {
            // A deadlock that survived the automatic retries: answer with a retryable
            // protocol error instead of a 500.
            $this->log('temporarily_unavailable', $clientId, null, ['reason' => 'refresh_deadlock']);

            throw new OAuthException('temporarily_unavailable', 'The authorization server is busy; please retry.', 503);
        }
    }

    /**
     * A client that loses the refresh_token grant cannot reactivate an existing
     * chain merely by restoring the grant later. Only the exact client owner of
     * the presented token may select the chain to revoke.
     */
    public function revokeRefreshTokenForDisallowedClient(string $clientId, string $refreshToken): void
    {
        $row = OAuthToken::query()
            ->where('refresh_token_hash', hash('sha256', $refreshToken))
            ->first();

        if (! $row instanceof OAuthToken || $row->client_id !== $clientId) {
            return;
        }

        $this->revoker()->revokeChain($row->chain_id);
    }

    /**
     * Whether the access personal access token backing this refresh row still exists
     * and belongs to the same principal that owns the OAuth row.
     */
    private function backingPatIsValid(OAuthToken $row): bool
    {
        $accessTokenId = $row->access_token_id;

        if ($accessTokenId === null) {
            return false;
        }

        $pat = PersonalAccessToken::find($accessTokenId);

        if (! $pat instanceof PersonalAccessToken) {
            return false;
        }

        $owner = $pat->tokenable;

        if (! $owner instanceof Model) {
            return false;
        }

        return (string) $owner->getMorphClass() === (string) $row->user_type
            && (string) $owner->getKey() === (string) $row->user_id;
    }

    /**
     * RFC 7009 revocation, authenticated as a specific client. Only a token that
     * belongs to that client's OAuth grant is affected: an ordinary personal
     * access token (created outside OAuth) or another client's token is left
     * untouched, and the endpoint still answers as if it succeeded.
     */
    public function revokeForClient(OAuthClient $client, string $plainToken): void
    {
        $refreshHash = hash('sha256', $plainToken);

        $row = OAuthToken::query()
            ->where('refresh_token_hash', $refreshHash)
            ->where('client_id', $client->client_id)
            ->first();

        if ($row instanceof OAuthToken) {
            $this->revokeChain($row->chain_id);
            $this->log('revoke', $client->client_id, (int) $row->user_id, ['kind' => 'refresh']);

            return;
        }

        if (str_contains($plainToken, '|')) {
            [$id, $secret] = explode('|', $plainToken, 2);
            $pat = PersonalAccessToken::find((int) $id);

            if ($pat instanceof PersonalAccessToken && hash_equals((string) $pat->token, hash('sha256', $secret))) {
                $tokenRow = OAuthToken::query()
                    ->where('access_token_id', (int) $pat->getKey())
                    ->where('client_id', $client->client_id)
                    ->first();

                if ($tokenRow instanceof OAuthToken) {
                    $this->revokeChain($tokenRow->chain_id);
                    $this->log('revoke', $client->client_id, (int) $tokenRow->user_id, ['kind' => 'access']);
                }
            }
        }
    }

    public function revokeAccessTokenId(?int $accessTokenId): void
    {
        $this->revoker()->revokeAccessTokenId($accessTokenId);
    }

    /**
     * Owner-scoped UI/API revocation. Audit only the call that atomically won
     * the active -> revoked transition; duplicate clicks are still safe and
     * reconcile any token rows left by an interrupted earlier attempt.
     *
     * @return array{chain: OAuthChain, transitioned: bool}|null
     */
    public function revokeAuthorizationForOwner(int $chainRowId, Model $owner): ?array
    {
        $result = $this->revoker()->revokeOwnedChain($chainRowId, $owner);

        if ($result !== null && $result['transitioned']) {
            $chain = $result['chain'];

            $this->log('revoke_ui', $chain->client_id, (int) $chain->user_id, [
                'source' => 'agent_guide',
                'chain_row_id' => (int) $chain->getKey(),
                'chain_id' => $chain->chain_id,
            ]);
        }

        return $result;
    }

    /**
     * Revoke every token issued under one authorization chain (all rotations).
     * Returns true only for the call that atomically moved the chain to revoked.
     */
    public function revokeChain(?string $chainId): bool
    {
        return $this->revoker()->revokeChain($chainId);
    }

    /**
     * @param  array<int, string>  $scopes
     * @param  array<int, string>  $tools
     * @param  list<string>  $abilities
     * @return array{access_token: string, refresh_token: string|null, expires_in: int, scopes: list<string>, tools: list<string>, token: OAuthToken}
     */
    private function issueTokenFor(
        Model $user,
        string $clientId,
        string $clientName,
        array $scopes,
        array $tools,
        array $abilities,
        string $chainId,
        bool $refreshGrantAlreadyPresent = false,
        bool $refreshGrantAllowed = true,
    ): array
    {
        $ttlMinutes = max(1, (int) config('cmf-agent.oauth.access_token_ttl_minutes', 60));

        // Internal issuance markers are never written to an access token or an
        // OAuth row, even when a legacy row still carries one.
        $abilities = self::splitInternalAbilities($abilities)['abilities'];

        $newToken = $user->createToken(
            \Illuminate\Support\Str::limit('oauth:'.$clientName, 60, ''),
            $abilities,
            now()->addMinutes($ttlMinutes),
        );

        $pat = $newToken->accessToken;
        $refreshPlain = null;
        $refreshHash = null;
        $refreshExpires = null;

        $canIssueRefresh = $refreshGrantAllowed
            && $this->willIssueRefreshToken($scopes)
            && ($refreshGrantAlreadyPresent || in_array(self::OFFLINE_ACCESS_ABILITY, $abilities, true));

        if ($canIssueRefresh) {
            if (! in_array(self::OFFLINE_ACCESS_ABILITY, $abilities, true)) {
                $abilities[] = self::OFFLINE_ACCESS_ABILITY;
            }

            $refreshPlain = Pkce::random(48);
            $refreshHash = hash('sha256', $refreshPlain);
            $refreshExpires = now()->addDays($this->refreshTokenTtlDays());
        }

        $row = OAuthToken::query()->create([
            'client_id' => $clientId,
            'user_id' => $user->getKey(),
            'user_type' => $user->getMorphClass(),
            'access_token_id' => $pat->getKey(),
            'refresh_token_hash' => $refreshHash,
            'chain_id' => $chainId,
            'scopes' => array_values($scopes),
            'tools' => array_values($tools),
            'abilities' => array_values($abilities),
            'expires_at' => now()->addMinutes($ttlMinutes),
            'refresh_expires_at' => $refreshExpires,
        ]);

        $this->log('token', $clientId, (int) $user->getKey(), ['scopes' => $scopes]);

        return [
            'access_token' => $newToken->plainTextToken,
            'refresh_token' => $refreshPlain,
            'expires_in' => $ttlMinutes * 60,
            'scopes' => array_values(array_intersect($scopes, ['read', 'write'])),
            'tools' => array_values($tools),
            'token' => $row,
        ];
    }

    private function freshChainId(): string
    {
        return bin2hex(random_bytes(20));
    }

    /**
     * Separate internal issuance markers (the confirmed refresh lifetime) from
     * the abilities that are safe to persist on access tokens.
     *
     * @param  array<int, mixed>  $abilities
     * @return array{abilities: list<string>, confirmedTtl: int|null}
     */
    private static function splitInternalAbilities(array $abilities): array
    {
        $clean = [];
        $confirmedTtl = null;

        foreach ($abilities as $ability) {
            if (! is_string($ability)) {
                continue;
            }

            if (str_starts_with($ability, self::CONFIRMED_REFRESH_PREFIX)) {
                $confirmedTtl = (int) substr($ability, strlen(self::CONFIRMED_REFRESH_PREFIX));

                continue;
            }

            $clean[] = $ability;
        }

        return ['abilities' => $clean, 'confirmedTtl' => $confirmedTtl];
    }

    /**
     * Take the stable per-authorization lock. Every mutation on a chain starts here
     * (refresh, replay and revocation), which is what keeps their lock order
     * identical. Returns the locked chain row, or null when it does not exist; a
     * caller that must not proceed without a locked chain (refresh) refuses when
     * it is missing.
     */
    private function lockChain(?string $chainId): ?OAuthChain
    {
        if ($chainId === null || $chainId === '') {
            return null;
        }

        return OAuthChain::query()->where('chain_id', $chainId)->lockForUpdate()->first();
    }

    /**
     * Internal token abilities: the workspace the token is pinned to (if any),
     * plus the offline_access bit when a refresh token accompanies it.
     *
     * No read/write ability and no tool list is ever written into a CMF token.
     * `read`/`write` are legacy scope names that old clients may still send;
     * they are accepted and echoed back but grant nothing. What the person may
     * actually call is decided on every request from the current role, tenant,
     * tool availability, business Policy and data range.
     *
     * @param  array<int, string>  $scopes
     * @param  array<int, string>  $tools
     * @return list<string>
     */
    public function abilitiesFor(array $scopes, array $tools, ?string $tenantSlug = null): array
    {
        $abilities = [];

        if ($tenantSlug !== null && trim($tenantSlug) !== '') {
            $abilities[] = 'tenant:'.trim($tenantSlug);
        }

        return $abilities;
    }

    /** @param  array<int, string>  $scopes */
    public function willIssueRefreshToken(array $scopes, ?OAuthClient $client = null): bool
    {
        return (bool) config('cmf-agent.oauth.refresh_token', true)
            && in_array('offline_access', $scopes, true)
            && ($client === null || $client->allowsGrant('refresh_token'));
    }

    public function refreshTokenTtlDays(): int
    {
        return max(1, (int) config('cmf-agent.oauth.refresh_token_ttl_days', 1));
    }

    /**
     * Resolve a requested scope string to a normalised list. Empty means "read".
     *
     * @return list<string>
     */
    public function normalizeScopes(mixed $scope): array
    {
        if ($scope !== null && ! is_string($scope)) {
            throw new OAuthException('invalid_scope', 'scope must be a space-delimited string.');
        }

        $raw = trim((string) $scope);

        if ($raw === '') {
            return ['read'];
        }

        $scopes = [];

        foreach (preg_split('/\s+/', $raw) ?: [] as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            if (! in_array($part, self::SCOPES, true)) {
                throw new OAuthException('invalid_scope', 'Unsupported scope: '.$part);
            }

            $scopes[] = $part;
        }

        if ($scopes === []) {
            return ['read'];
        }

        return array_values(array_unique($scopes));
    }

    /** @param  array<string, mixed>  $meta */
    public function log(string $type, ?string $clientId, ?int $userId, array $meta = []): void
    {
        try {
            DB::table('cmf_agent_oauth_events')->insert([
                'type' => $type,
                'client_id' => $clientId,
                'user_id' => $userId,
                'ip' => request()->ip(),
                'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('CMF Agent OAuth event could not be recorded.', ['type' => $type, 'exception_type' => $exception::class]);
        }
    }
}

/** @internal carries the chain of a replayed authorization code. */
final class CodeReplay extends RuntimeException
{
    public function __construct(public readonly ?string $chainId)
    {
        parent::__construct('Authorization code replayed.');
    }
}

/** @internal carries the chain whose confirmed refresh promise no longer matches config. */
final class ConfirmedRefreshPolicyChanged extends RuntimeException
{
    public function __construct(public readonly string $chainId)
    {
        parent::__construct('Confirmed refresh policy changed.');
    }
}

/** @internal carries the chain identity of a reused (already rotated) refresh token. */
final class RefreshReuse extends RuntimeException
{
    public function __construct(public readonly string $chainId)
    {
        parent::__construct('Refresh token reused.');
    }
}

/**
 * @internal carries the chain of a refresh attempt that must not rotate.
 * $revokeChain is true when the chain should be ended (a backing PAT vanished or
 * no longer belongs to the same principal); false when the chain is already dead
 * and only the refusal is needed.
 */
final class RefreshInvalidGrant extends RuntimeException
{
    public function __construct(
        public readonly string $chainId,
        public readonly bool $revokeChain,
    ) {
        parent::__construct('Refresh grant is no longer valid.');
    }
}
