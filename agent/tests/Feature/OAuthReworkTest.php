<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Regression coverage for the second review round: shared rate-limit/auth
 * identity, unified redirect_uri validation of stored values, DCR metadata
 * validation, serialised chain rotation/revocation, and the defensive
 * chain-id migration. Everything is exercised through the real endpoints.
 */
final class OAuthReworkTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), SanctumServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('cmf-agent.agent_access', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('cmf-agent.tools', [RegisteredTestTool::class, WritingTestTool::class]);
        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('cmf-agent.oauth.dynamic_client_registration', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(dirname((new \ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    // ---- #3 shared client identity between auth and rate limiting ----

    public function test_token_rate_limit_is_keyed_on_the_authenticated_basic_client_not_the_body(): void
    {
        config(['cmf-agent.oauth.rate_limits.token' => '2,1']);
        $client = $this->registerClient(['token_endpoint_auth_method' => 'client_secret_basic']);
        $basic = 'Basic '.base64_encode($client['client_id'].':'.$client['client_secret']);

        $statuses = [];

        for ($i = 1; $i <= 3; $i++) {
            $statuses[] = $this->postJson('/oauth/token', [
                // A rotatable body client_id must not create a fresh bucket.
                'client_id' => 'spoof-'.$i,
                'grant_type' => 'authorization_code',
                'code' => 'nope',
                'redirect_uri' => $client['redirect_uris'][0],
                'code_verifier' => 'x',
            ], ['Authorization' => $basic])->getStatusCode();
        }

        $this->assertNotSame(429, $statuses[0]);
        $this->assertNotSame(429, $statuses[1]);
        $this->assertSame(429, $statuses[2], 'Third request from the same Basic client must be throttled.');
    }

    public function test_revoke_rate_limit_is_keyed_on_the_authenticated_basic_client(): void
    {
        config(['cmf-agent.oauth.rate_limits.revoke' => '2,1']);
        $client = $this->registerClient(['token_endpoint_auth_method' => 'client_secret_basic']);
        $basic = 'Basic '.base64_encode($client['client_id'].':'.$client['client_secret']);

        $statuses = [];

        for ($i = 1; $i <= 3; $i++) {
            $statuses[] = $this->postJson('/oauth/revoke', [
                'client_id' => 'spoof-'.$i,
                'token' => 'irrelevant',
            ], ['Authorization' => $basic])->getStatusCode();
        }

        $this->assertNotSame(429, $statuses[0]);
        $this->assertNotSame(429, $statuses[1]);
        $this->assertSame(429, $statuses[2]);
    }

    // ---- #4 stored redirect_uri values are validated before matching ----

    public function test_a_stored_invalid_redirect_uri_is_never_matched(): void
    {
        $this->legacyClient('legacybad', ['https://client.test/cb#frag']);
        $this->actingAs($this->actor(), 'web');
        [, $challenge] = $this->pkce();

        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => 'legacybad',
            'redirect_uri' => 'https://client.test/cb#frag',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
        ]))->assertStatus(400);

        $this->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => 'legacybad',
            'redirect_uri' => 'https://client.test/cb#frag',
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'tools' => ['registered_test_tool'],
        ])->assertStatus(400);
    }

    public function test_public_loopback_still_ignores_only_the_port(): void
    {
        $this->actingAs($this->actor(), 'web');
        $client = $this->registerClient(['redirect_uris' => ['http://127.0.0.1:8000/cb']]);
        [, $challenge] = $this->pkce();

        // Different port on loopback is accepted for a public client.
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => 'http://127.0.0.1:9999/cb',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
        ]))->assertOk();
    }

    // ---- #5 DCR metadata is validated, not turned into a 500 ----

    public function test_dcr_rejects_nested_grant_types_with_400(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Bad',
            'redirect_uris' => ['https://client.test/cb'],
            'grant_types' => [['authorization_code']],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    public function test_dcr_rejects_oversize_tenant_slug_with_400(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Bad',
            'redirect_uris' => ['https://client.test/cb'],
            'tenant_slug' => str_repeat('a', 300),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    public function test_dcr_rejects_non_string_tenant_slug_with_400(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Bad',
            'redirect_uris' => ['https://client.test/cb'],
            'tenant_slug' => ['nested'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    // ---- #2 one refresh token is redeemed once; the chain lock serialises it ----

    public function test_a_single_refresh_token_can_only_be_redeemed_once(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');
        [$verifier, $challenge] = $this->pkce();
        $code = $this->approve($client, $challenge, 'read offline_access');
        $first = $this->exchange($client, $code, $verifier)->assertOk();
        $refresh = (string) $first->json('refresh_token');

        // First redemption rotates the chain; the second is a reuse and is refused.
        $this->refresh($client, $refresh)->assertOk();
        $this->refresh($client, $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_revoking_the_current_access_token_revokes_the_whole_chain(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');
        [$verifier, $challenge] = $this->pkce();
        $code = $this->approve($client, $challenge, 'read offline_access');
        $first = $this->exchange($client, $code, $verifier)->assertOk();
        $rotated = $this->refresh($client, (string) $first->json('refresh_token'))->assertOk();
        $access2 = (string) $rotated->json('access_token');
        $refresh2 = (string) $rotated->json('refresh_token');

        $this->postJson('/oauth/revoke', [
            'client_id' => $client['client_id'],
            'token' => $access2,
        ])->assertOk();

        // The whole chain is dead, so the rotated refresh token no longer works.
        $this->refresh($client, $refresh2)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    // ---- #6 defensive chain-id migration ----

    public function test_fresh_install_has_the_chain_schema(): void
    {
        $this->assertTrue(Schema::hasTable('cmf_agent_oauth_chains'));
        $this->assertTrue(Schema::hasColumn('cmf_agent_oauth_codes', 'chain_id'));
        $this->assertTrue(Schema::hasColumn('cmf_agent_oauth_tokens', 'chain_id'));
    }

    public function test_binary_user_type_collation_migration_is_safe_on_sqlite(): void
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_14_000001_enforce_binary_user_type_collation.php';
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertTrue(Schema::hasColumn('cmf_agent_oauth_chains', 'user_type'));
        $this->assertTrue(Schema::hasColumn('cmf_agent_oauth_tokens', 'user_type'));
        $this->assertTrue(Schema::hasColumn('cmf_agent_oauth_codes', 'user_type'));
    }

    public function test_refresh_expiry_backfill_uses_the_legacy_thirty_day_policy(): void
    {
        $createdAt = now()->subDays(40)->startOfSecond();

        DB::table('cmf_agent_oauth_tokens')->insert([
            [
                'client_id' => 'legacy-null-refresh',
                'user_id' => 1,
                'user_type' => 'x',
                'access_token_id' => null,
                'refresh_token_hash' => hash('sha256', 'legacy-refresh'),
                'scopes' => json_encode(['read', 'offline_access']),
                'tools' => json_encode([]),
                'abilities' => json_encode(['read']),
                'chain_id' => null,
                'expires_at' => null,
                'refresh_expires_at' => null,
                'revoked_at' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
            [
                'client_id' => 'legacy-no-refresh',
                'user_id' => 1,
                'user_type' => 'x',
                'access_token_id' => null,
                'refresh_token_hash' => null,
                'scopes' => json_encode(['read']),
                'tools' => json_encode([]),
                'abilities' => json_encode(['read']),
                'chain_id' => null,
                'expires_at' => null,
                'refresh_expires_at' => null,
                'revoked_at' => null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ],
        ]);

        $migration = require __DIR__.'/../../database/migrations/2026_12_14_000002_backfill_legacy_oauth_refresh_expiry.php';
        $migration->up();

        $backfilled = DB::table('cmf_agent_oauth_tokens')
            ->where('client_id', 'legacy-null-refresh')
            ->value('refresh_expires_at');
        $this->assertNotNull($backfilled);
        $this->assertTrue(
            \Illuminate\Support\Carbon::parse($backfilled)->equalTo($createdAt->copy()->addDays(OAuthToken::LEGACY_REFRESH_TTL_DAYS)),
        );
        $this->assertNull(
            DB::table('cmf_agent_oauth_tokens')->where('client_id', 'legacy-no-refresh')->value('refresh_expires_at'),
        );
    }

    public function test_incremental_migration_revokes_legacy_authorizations(): void
    {
        DB::table('cmf_agent_oauth_tokens')->insert([
            'client_id' => 'legacy',
            'user_id' => 1,
            'user_type' => 'x',
            'access_token_id' => null,
            'refresh_token_hash' => null,
            'scopes' => json_encode(['read']),
            'tools' => json_encode([]),
            'abilities' => json_encode(['read']),
            'chain_id' => null,
            'expires_at' => null,
            'refresh_expires_at' => null,
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('cmf_agent_oauth_codes')->insert([
            'code_hash' => 'legacy-code-hash',
            'client_id' => 'legacy',
            'user_id' => 1,
            'user_type' => 'x',
            'redirect_uri' => 'https://client.test/cb',
            'scopes' => json_encode(['read']),
            'tools' => json_encode([]),
            'abilities' => json_encode(['read']),
            'chain_id' => null,
            'code_challenge' => 'abc',
            'code_challenge_method' => 'S256',
            'expires_at' => now()->addMinutes(5),
            'consumed_at' => null,
            'access_token_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->revokeLegacyAuthorizations();

        $this->assertNotNull(DB::table('cmf_agent_oauth_tokens')->where('client_id', 'legacy')->value('revoked_at'));
        $this->assertNotNull(DB::table('cmf_agent_oauth_codes')->where('code_hash', 'legacy-code-hash')->value('consumed_at'));
    }

    public function test_incremental_migration_backfills_chain_rows_for_chained_grants(): void
    {
        DB::table('cmf_agent_oauth_tokens')->insert([
            'client_id' => 'chained',
            'user_id' => 7,
            'user_type' => 'x',
            'access_token_id' => null,
            'refresh_token_hash' => null,
            'scopes' => json_encode(['read']),
            'tools' => json_encode([]),
            'abilities' => json_encode(['read']),
            'chain_id' => 'chain-backfill-1',
            'expires_at' => null,
            'refresh_expires_at' => null,
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->backfillChains();

        $this->assertTrue(DB::table('cmf_agent_oauth_chains')->where('chain_id', 'chain-backfill-1')->exists());
    }

    public function test_incremental_migration_up_is_idempotent_on_a_fresh_schema(): void
    {
        $this->migration()->up();

        $this->assertTrue(Schema::hasTable('cmf_agent_oauth_chains'));
        $this->assertTrue(Schema::hasColumn('cmf_agent_oauth_tokens', 'chain_id'));
    }

    // ---- third review round: legacy PATs, code-chain backfill, missing-chain refresh, DCR method type, exact id ----

    public function test_incremental_migration_deletes_legacy_oauth_personal_access_tokens_only(): void
    {
        $actor = $this->actor();
        $legacyPat = $actor->createToken('oauth:legacy', ['read'])->accessToken;
        $manualPat = $actor->createToken('manual pat', ['read'])->accessToken;

        DB::table('cmf_agent_oauth_tokens')->insert([
            'client_id' => 'legacy-token',
            'user_id' => $actor->getKey(),
            'user_type' => $actor->getMorphClass(),
            'access_token_id' => $legacyPat->getKey(),
            'refresh_token_hash' => null,
            'scopes' => json_encode(['read']),
            'tools' => json_encode([]),
            'abilities' => json_encode(['read']),
            'chain_id' => null,
            'expires_at' => null,
            'refresh_expires_at' => null,
            'revoked_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->revokeLegacyAuthorizations();

        // The MCP guard authenticates the PAT directly, so the upgrade must delete it.
        $this->assertNull(\Laravel\Sanctum\PersonalAccessToken::find($legacyPat->getKey()));
        // A personal access token that was never part of an OAuth grant still works.
        $this->assertNotNull(\Laravel\Sanctum\PersonalAccessToken::find($manualPat->getKey()));
        $this->assertNotNull(DB::table('cmf_agent_oauth_tokens')->where('client_id', 'legacy-token')->value('revoked_at'));
    }

    public function test_incremental_migration_backfills_chain_rows_from_unexchanged_codes(): void
    {
        DB::table('cmf_agent_oauth_codes')->insert([
            'code_hash' => 'code-with-chain',
            'client_id' => 'candidate',
            'user_id' => 9,
            'user_type' => 'x',
            'redirect_uri' => 'https://client.test/cb',
            'scopes' => json_encode(['read']),
            'tools' => json_encode([]),
            'abilities' => json_encode(['read']),
            'chain_id' => 'chain-from-code-1',
            'code_challenge' => 'abc',
            'code_challenge_method' => 'S256',
            'expires_at' => now()->addMinutes(5),
            'consumed_at' => null,
            'access_token_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->migration()->backfillChains();

        $this->assertTrue(DB::table('cmf_agent_oauth_chains')->where('chain_id', 'chain-from-code-1')->exists());
    }

    public function test_refresh_is_refused_when_its_chain_row_is_missing(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');
        [$verifier, $challenge] = $this->pkce();
        $code = $this->approve($client, $challenge, 'read offline_access');
        $first = $this->exchange($client, $code, $verifier)->assertOk();
        $refresh = (string) $first->json('refresh_token');

        // Simulate the upgrade gap: a token with a chain id but no chain row to lock.
        DB::table('cmf_agent_oauth_chains')->where('client_id', $client['client_id'])->delete();

        $this->refresh($client, $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_dcr_rejects_non_string_token_endpoint_auth_method_with_400(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Bad',
            'redirect_uris' => ['https://client.test/cb'],
            'token_endpoint_auth_method' => ['client_secret_basic'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    public function test_client_lookup_rejects_a_case_variant_of_a_stored_id(): void
    {
        // Under MySQL's default utf8mb4_unicode_ci collation a differently-cased id
        // resolves to the same row; the registry must refuse it byte-for-byte so auth
        // and the rate-limit bucket can never disagree about which client this is.
        $this->legacyClient('CaseSensitiveId', ['https://client.test/cb']);
        $registry = app(\Quansitech\Cmf\Agent\OAuth\OAuthClientRegistry::class);

        $this->assertSame('CaseSensitiveId', $registry->find('CaseSensitiveId')?->client_id);
        $this->assertNull($registry->find('casesensitiveid'));
        $this->assertNull($registry->find('CASESENSITIVEID'));
    }

    // ---- helpers ----

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_12_11_000001_add_chain_id_and_revoke_legacy_oauth.php';
    }

    /** @param  array<int, string>  $redirectUris */
    private function legacyClient(string $clientId, array $redirectUris): void
    {
        OAuthClient::query()->create([
            'client_id' => $clientId,
            'name' => 'Legacy client',
            'secret_hash' => null,
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
            'is_first_party' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function registerClient(array $overrides = []): array
    {
        $payload = array_merge([
            'client_name' => 'Test Client',
            'redirect_uris' => ['https://client.test/callback'],
            'token_endpoint_auth_method' => 'none',
        ], $overrides);

        return $this->postJson('/oauth/register', $payload)->assertStatus(201)->json();
    }

    /** @return array{0: string, 1: string} */
    private function pkce(): array
    {
        $verifier = Pkce::random(50);

        return [$verifier, Pkce::challenge($verifier)];
    }

    /** @param  array<string, mixed>  $client */
    private function approve(array $client, string $challenge, string $scope = 'read'): string
    {
        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'state' => 'st',
        ]))->assertOk();

        $response = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'state' => 'st',
            ...$this->consentNonceField($consent),
        ])->assertRedirect();

        $query = $this->queryParams($response);
        $this->assertArrayNotHasKey('error', $query);
        $this->assertArrayHasKey('code', $query);

        return (string) $query['code'];
    }

    /** @param  array<string, mixed>  $client */
    private function exchange(array $client, string $code, string $verifier): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ]);
    }

    /** @param  array<string, mixed>  $client */
    private function refresh(array $client, string $refreshToken): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $refreshToken,
        ]);
    }

    /** @return array<string, mixed> */
    private function queryParams(TestResponse $response): array
    {
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    private function actor(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Test actor',
            'email' => 'actor@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
    }

    // ---- 第六轮：loopback 开关统一 + is_first_party 严格 true ----

    public function test_loopback_switch_off_rejects_http_loopback_redirects(): void
    {
        $this->actingAs($this->actor(), 'web');
        $client = $this->registerClient(['redirect_uris' => ['http://127.0.0.1:8000/cb']]);
        [, $challenge] = $this->pkce();

        config(['cmf-agent.oauth.allowed_loopback_redirects' => false]);

        // 关闭后：新注册的 http 回环也被拒绝。
        $this->postJson('/oauth/register', [
            'client_name' => 'LB',
            'redirect_uris' => ['http://127.0.0.1:8000/cb'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(400);

        // 关闭后：已注册回环 URI 的“忽略端口”放行也不再生效。
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => 'http://127.0.0.1:9999/cb',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
        ]))->assertStatus(400);
    }

    public function test_configured_client_first_party_requires_explicit_true(): void
    {
        config(['cmf-agent.oauth.clients' => [
            'fp' => [
                'name' => 'FP',
                'redirect_uris' => ['https://a.test/cb'],
                'grant_types' => ['authorization_code'],
                'token_endpoint_auth_method' => 'none',
                'is_first_party' => true,
            ],
            'np' => [
                'name' => 'NP',
                'redirect_uris' => ['https://b.test/cb'],
                'grant_types' => ['authorization_code'],
                'token_endpoint_auth_method' => 'none',
            ],
            'str' => [
                'name' => 'STR',
                'redirect_uris' => ['https://c.test/cb'],
                'grant_types' => ['authorization_code'],
                'token_endpoint_auth_method' => 'none',
                'is_first_party' => 'true',
            ],
        ]]);

        $registry = app(\Quansitech\Cmf\Agent\OAuth\OAuthClientRegistry::class);

        $this->assertTrue($registry->find('fp')?->is_first_party, '显式 true 才算首方');
        $this->assertFalse($registry->find('np')?->is_first_party, '缺省不得被视为首方');
        $this->assertFalse($registry->find('str')?->is_first_party, '字符串 "true" 不得被宽松转换为首方');
    }


    public function test_completed_batch_and_quiet_pat_deletions_cannot_refresh(): void
    {
        $this->actingAs($this->actor(), 'web');
        foreach (['batch', 'quiet', 'single', 'mismatch'] as $mode) {
            $client = $this->registerClient();
            [$verifier, $challenge] = $this->pkce();
            $code = $this->approve($client, $challenge, 'read offline_access');
            $first = $this->exchange($client, $code, $verifier)->assertOk();
            $id = (int) explode('|', (string) $first->json('access_token'))[0];
            $chain = DB::table('cmf_agent_oauth_tokens')->where('access_token_id', $id)->value('chain_id');
            $pat = \Laravel\Sanctum\PersonalAccessToken::findOrFail($id);
            if ($mode === 'batch') {
                \Laravel\Sanctum\PersonalAccessToken::whereKey($id)->delete();
            } elseif ($mode === 'quiet') {
                $pat->deleteQuietly();
            } elseif ($mode === 'single') {
                $pat->delete();
            } else {
                DB::table('personal_access_tokens')->where('id', $id)->update(['tokenable_id' => 999999]);
            }
            $this->refresh($client, (string) $first->json('refresh_token'))
                ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
            $this->assertNotNull(DB::table('cmf_agent_oauth_chains')->where('chain_id', $chain)->value('revoked_at'), $mode);
        }
    }
}
