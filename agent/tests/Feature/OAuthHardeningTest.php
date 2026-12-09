<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Regression coverage for the review findings on the OAuth authorization
 * server: consent must not widen the grant, revocation must be chain-precise
 * and client-authenticated, a deleted PAT must kill its refresh token, PKCE and
 * redirect_uri are validated at the real endpoints, and DCR returns 400 (not
 * 500) on bad metadata. Everything goes through the real HTTP routes.
 */
final class OAuthHardeningTest extends TestCase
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

    public function test_consent_page_does_not_preselect_write_tools_and_offers_allow_all(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');

        $html = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => Pkce::challenge(Pkce::random(50)),
            'code_challenge_method' => 'S256',
            'scope' => 'read write',
        ]))->assertOk()->getContent();

        // Read tool pre-selected, write tool NOT pre-selected.
        $this->assertStringContainsString('value="registered_test_tool" checked', (string) $html);
        $this->assertStringNotContainsString('value="writing_test_tool" checked', (string) $html);
        // An explicit "allow all" opt-in is offered.
        $this->assertStringContainsString('name="allow_all"', (string) $html);
    }

    public function test_empty_tool_selection_is_refused(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $response = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'tools' => [],
            'state' => 'st',
        ])->assertRedirect();

        $query = $this->queryParams($response);
        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
    }

    public function test_allow_all_grants_only_role_permitted_tools(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read', [], true);
        $token = $this->exchange($client, $code, $verifier)->assertOk();
        $access = (string) $token->json('access_token');

        // Read role: the read-only tool is callable, the write tool is not included.
        $this->mcp($access)->assertOk()
            ->assertJsonFragment(['name' => 'registered_test_tool'])
            ->assertJsonMissing(['name' => 'writing_test_tool']);
    }

    public function test_authorization_code_replay_also_revokes_a_rotated_successor(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read offline_access');
        $first = $this->exchange($client, $code, $verifier)->assertOk();
        $refresh = (string) $first->json('refresh_token');

        $rotated = $this->refresh($client, $refresh)->assertOk();
        $access2 = (string) $rotated->json('access_token');
        $this->mcp($access2)->assertOk();

        // Replaying the original code revokes the whole chain, including the rotated token.
        $this->exchange($client, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcp($access2)->assertUnauthorized();
    }

    public function test_refresh_reuse_only_revokes_that_one_authorization_chain(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');

        [$vA, $cA] = $this->pkce();
        $codeA = $this->approve($client, $cA, 'read offline_access');
        $a1 = $this->exchange($client, $codeA, $vA)->assertOk();

        [$vB, $cB] = $this->pkce();
        $codeB = $this->approve($client, $cB, 'read offline_access');
        $b = $this->exchange($client, $codeB, $vB)->assertOk();
        $accessB = (string) $b->json('access_token');

        // Rotate chain A once, then reuse A's first refresh token.
        $refreshA = (string) $a1->json('refresh_token');
        $rotatedA = $this->refresh($client, $refreshA)->assertOk();
        $accessA2 = (string) $rotatedA->json('access_token');

        $this->refresh($client, $refreshA)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // Chain A is dead, chain B (a separate authorization) is untouched.
        $this->mcp($accessA2)->assertUnauthorized();
        $this->mcp($accessB)->assertOk();
    }

    public function test_deleting_the_pat_revokes_its_refresh_token(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read offline_access');
        $token = $this->exchange($client, $code, $verifier)->assertOk();
        $access = (string) $token->json('access_token');
        $refresh = (string) $token->json('refresh_token');

        [$id] = explode('|', $access, 2);
        PersonalAccessToken::query()->findOrFail((int) $id)->delete();

        // The refresh token that backed the deleted PAT must no longer work.
        $this->refresh($client, $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_revoke_requires_client_auth_and_never_touches_a_manual_pat(): void
    {
        // A personal access token minted outside OAuth must survive a revoke call.
        $manual = $this->actor()->createToken('manual', ['read'])->plainTextToken;
        $client = $this->registerClient();

        $this->postJson('/oauth/revoke', ['token' => $manual, 'client_id' => $client['client_id']])
            ->assertOk()->assertContent('');

        $this->mcp($manual)->assertOk();

        // A confidential client that presents the wrong secret is refused.
        $secretClient = $this->registerClient(['token_endpoint_auth_method' => 'client_secret_basic']);
        $this->postJson('/oauth/revoke', ['token' => 'anything'], [
            'Authorization' => 'Basic '.base64_encode($secretClient['client_id'].':wrong-secret'),
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_revoke_by_the_owning_client_kills_the_token(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read');
        $access = (string) $this->exchange($client, $code, $verifier)->assertOk()->json('access_token');
        $this->mcp($access)->assertOk();

        $this->postJson('/oauth/revoke', ['token' => $access, 'client_id' => $client['client_id']])
            ->assertOk()->assertContent('');

        $this->mcp($access)->assertUnauthorized();
    }

    public function test_pkce_challenge_shape_is_enforced(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');

        $response = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => 'too-short',
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ]))->assertRedirect();

        $this->assertSame('invalid_request', $this->queryParams($response)['error'] ?? null);
    }

    public function test_redirect_uri_validation_rejects_fragments_userinfo_and_wildcards(): void
    {
        foreach ([
            'https://client.test/cb#frag',
            'https://user:pass@client.test/cb',
            'https://*.client.test/cb',
            'http://client.test/cb',
        ] as $bad) {
            $this->postJson('/oauth/register', [
                'client_name' => 'Bad',
                'redirect_uris' => [$bad],
                'token_endpoint_auth_method' => 'none',
            ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
        }

        // A normal https loopback-free redirect still registers.
        $this->registerClient(['redirect_uris' => ['https://ok.client.test/callback']]);
    }

    public function test_dcr_bad_metadata_returns_400_not_500(): void
    {
        $this->postJson('/oauth/register', [
            'client_name' => 'Bad',
            'redirect_uris' => ['https://client.test/cb'],
            'response_types' => ['token'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');

        $this->postJson('/oauth/register', [
            'client_name' => 'Bad',
            'redirect_uris' => 'not-an-array',
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_client_metadata');
    }

    public function test_a_cached_oauth_route_is_refused_after_being_disabled_at_runtime(): void
    {
        // Routes were loaded at boot with oauth.enabled=true; flipping it off must
        // still make the (now cached) route refuse at the request entry point.
        config(['cmf-agent.oauth.enabled' => false]);

        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/oauth/token')->assertNotFound();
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

    /**
     * @param  array<int, string>  $tools
     */
    private function approve(array $client, string $challenge, string $scope = 'read', array $tools = ['registered_test_tool'], bool $allowAll = false, ?string $state = 'st'): string
    {
        $payload = [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'tools' => $tools,
        ];

        if ($allowAll) {
            $payload['allow_all'] = '1';
        }

        if ($state !== null) {
            $payload['state'] = $state;
        }

        $response = $this->post('/oauth/authorize', $payload)->assertRedirect();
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

    private function mcp(?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $headers = ['Accept' => 'application/json, text/event-stream'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [],
        ], $headers);
    }
    /**
     * 临时注册 deleting 监听器并在结束后恢复原有监听器，避免污染同进程后续用例。
     *
     * @param  callable(): mixed  $fn
     */
    public function test_internal_revocation_suppression_is_exact_and_nested_safe(): void
    {
        [$clientA, $idA] = $this->oauthReadToken();
        $actor = \Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser::query()->firstWhere('email', 'actor@example.test');
        $chainA = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $idA)->value('chain_id');
        [$clientB, $idB, $refreshB] = $this->oauthReadToken($actor);
        $chainB = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $idB)->value('chain_id');

        // Internal chain revocation deletes A's PAT with module-listener suppression.
        $this->app->make(\Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::class)->revokeChain((string) $chainA);
        $this->assertNull(PersonalAccessToken::query()->find($idA));
        $this->assertTrue(PersonalAccessToken::query()->whereKey($idB)->exists());

        // A separate PAT deleted in the same process must still reach this module's listener.
        $suppressedAtDeleted = null;
        $this->withTemporaryDeletedListener(
            static function (PersonalAccessToken $token) use (&$suppressedAtDeleted): void {
                $suppressedAtDeleted = \Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::suppressesDeletingListener($token);
            },
            static fn (): bool => PersonalAccessToken::query()->findOrFail($idB)->delete(),
        );

        $this->assertFalse($suppressedAtDeleted);
        $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainB)->value('revoked_at'));
        $this->refresh($clientB, $refreshB)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_transactional_external_delete_prelocks_chain_before_pat_delete(): void
    {
        [, $id, $refresh] = $this->oauthReadToken();
        $baselineLevel = \Illuminate\Support\Facades\DB::connection()->transactionLevel();
        $chainId = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id)->value('chain_id');
        $events = [];
        $revokerClass = \Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::class;
        $revokerClass::$prelockTestHook = static function (PersonalAccessToken $token) use (&$events): void {
            $events[] = 'prelock:'.$token->getKey();
        };
        $this->withTemporaryDeletingListener(
            static function (PersonalAccessToken $token) use (&$events): void { $events[] = 'deleting:'.$token->getKey(); },
            static function () use ($id): void {
                \Illuminate\Support\Facades\DB::connection()->transaction(static function () use ($id): void {
                    PersonalAccessToken::query()->findOrFail($id)->delete();
                });
            },
        );
        $revokerClass::$prelockTestHook = null;

        $this->assertSame(['prelock:'.$id, 'deleting:'.$id], $events, '外层事务中 chain 预锁必须先于 PAT 删除');
        $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));
        $this->assertSame($baselineLevel, \Illuminate\Support\Facades\DB::connection()->transactionLevel());
    }

    public function test_delete_or_fail_revokes_chain_and_host_deleted_exception_leaves_no_package_transaction(): void
    {
        [, $id, $refresh] = $this->oauthReadToken();
        $baselineLevel = \Illuminate\Support\Facades\DB::connection()->transactionLevel();
        $actor = \Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser::query()->firstWhere('email', 'actor@example.test');
        $chainId = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id)->value('chain_id');
        PersonalAccessToken::query()->findOrFail($id)->deleteOrFail();
        $this->assertNull(PersonalAccessToken::query()->find($id));
        $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));

        [, $id2] = $this->oauthReadToken($actor);
        $chainId2 = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id2)->value('chain_id');
        $pat = PersonalAccessToken::query()->findOrFail($id2);
        try {
            $this->withTemporaryDeletedListener(
                static function (): void { throw new \RuntimeException('host deleted observer refused'); },
                static fn (): bool => $pat->delete(),
            );
            $this->fail('宿主 deleted 监听器抛错时 delete() 应传播异常。');
        } catch (\RuntimeException $exception) {
            $this->assertSame('host deleted observer refused', $exception->getMessage());
        }
        $this->assertNull(PersonalAccessToken::query()->find($id2));
        $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId2)->value('revoked_at'));
        $this->assertSame($baselineLevel, \Illuminate\Support\Facades\DB::connection()->transactionLevel());
    }

    public function test_cross_connection_pat_deletion_fails_closed(): void
    {
        [, $id, $refresh] = $this->oauthReadToken();
        $chainId = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id)->value('chain_id');
        config(['database.connections.w34_foreign' => config('database.connections.sqlite')]);
        $foreign = PersonalAccessToken::query()->findOrFail($id)->setConnection('w34_foreign');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('同一数据库连接');
        $this->app->make(\Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::class)->prelockForDeletingPat($foreign);
    }

    public function test_deleted_event_runs_after_database_delete_and_before_chain_revocation(): void
    {
        [, $id] = $this->oauthReadToken();
        $chainId = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id)->value('chain_id');
        $observed = null;

        $this->withPrependedDeletedListener(
            static function (PersonalAccessToken $token) use (&$observed, $id, $chainId): void {
                $observed = [
                    'pat_row_exists' => \Illuminate\Support\Facades\DB::table('personal_access_tokens')->where('id', $id)->exists(),
                    'model_exists' => $token->exists,
                    'chain_revoked' => \Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at') !== null,
                ];
            },
            static fn (): bool => PersonalAccessToken::query()->findOrFail($id)->delete(),
        );

        $this->assertSame([
            'pat_row_exists' => false,
            'model_exists' => false,
            'chain_revoked' => false,
        ], $observed, 'deleted 触发时数据库 DELETE 必须已完成，且撤销尚未开始');
        $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));
    }

    public function test_deleted_revokes_chains_added_after_prelock(): void
    {
        [, $id] = $this->oauthReadToken();
        $original = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id)->firstOrFail();
        $chainA = (string) $original->chain_id;
        $chainB = 'w34-late-'.bin2hex(random_bytes(6));

        $this->withTemporaryDeletingListener(
            static function (PersonalAccessToken $token) use ($original, $chainB): void {
                \Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->create([
                    'chain_id' => $chainB,
                    'client_id' => $original->client_id,
                    'user_id' => $original->user_id,
                    'user_type' => $original->user_type,
                ]);
                \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->create([
                    'client_id' => $original->client_id,
                    'user_id' => $original->user_id,
                    'user_type' => $original->user_type,
                    'access_token_id' => $token->getKey(),
                    'refresh_token_hash' => hash('sha256', $chainB),
                    'scopes' => [], 'tools' => [], 'abilities' => [],
                    'chain_id' => $chainB,
                ]);
            },
            static fn (): bool => PersonalAccessToken::query()->findOrFail($id)->delete(),
        );

        foreach ([$chainA, $chainB] as $chainId) {
            $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));
        }
    }

    public function test_nested_pat_delete_does_not_revoke_vetoed_outer_chain(): void
    {
        [$clientA, $idA, $refreshA] = $this->oauthReadToken();
        $actor = \Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser::query()->firstWhere('email', 'actor@example.test');
        [, $idB] = $this->oauthReadToken($actor);
        $chainA = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $idA)->value('chain_id');
        $chainB = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $idB)->value('chain_id');
        $baseline = \Illuminate\Support\Facades\DB::connection()->transactionLevel();

        $this->withTemporaryDeletingListener(
            static function (PersonalAccessToken $token) use ($idA, $idB): ?bool {
                if ($token->getKey() !== $idA) {
                    return null;
                }

                PersonalAccessToken::query()->findOrFail($idB)->delete();

                return false; // host vetoes the outer delete after the nested delete completed
            },
            static fn (): bool => PersonalAccessToken::query()->findOrFail($idA)->delete(),
        );

        $this->assertTrue(PersonalAccessToken::query()->whereKey($idA)->exists());
        $this->assertNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainA)->value('revoked_at'));
        $this->assertFalse(PersonalAccessToken::query()->whereKey($idB)->exists());
        $this->assertNotNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainB)->value('revoked_at'));
        $this->assertSame($baseline, \Illuminate\Support\Facades\DB::connection()->transactionLevel());
        $this->refresh($clientA, $refreshA)->assertOk();
    }

    public function test_cross_connection_deleted_path_fails_closed_without_delete_or_revocation(): void
    {
        [, $id] = $this->oauthReadToken();
        $chainId = \Quansitech\Cmf\Agent\OAuth\Models\OAuthToken::query()->where('access_token_id', $id)->value('chain_id');
        $baseline = \Illuminate\Support\Facades\DB::connection()->transactionLevel();
        config(['database.connections.w34_foreign' => config('database.connections.sqlite')]);
        $foreign = PersonalAccessToken::query()->findOrFail($id)->setConnection('w34_foreign');

        try {
            $foreign->delete();
            $this->fail('跨连接删除必须 fail closed。');
        } catch (\RuntimeException $exception) {
            $this->assertSame('PAT 与 OAuth 授权必须使用同一数据库连接。', $exception->getMessage());
        }

        $this->assertTrue(PersonalAccessToken::query()->whereKey($id)->exists());
        $this->assertNull(\Quansitech\Cmf\Agent\OAuth\Models\OAuthChain::query()->where('chain_id', $chainId)->value('revoked_at'));
        $this->assertSame($baseline, \Illuminate\Support\Facades\DB::connection()->transactionLevel());
    }

    /**
     * @param  callable(): mixed  $fn
     */
    private function withTemporaryDeletedListener(callable $listener, callable $fn): mixed
    {
        $dispatcher = PersonalAccessToken::getEventDispatcher();
        $event = 'eloquent.deleted: '.PersonalAccessToken::class;
        $before = $dispatcher->getRawListeners()[$event] ?? [];
        $dispatcher->listen($event, $listener);

        try {
            return $fn();
        } finally {
            $dispatcher->forget($event);

            foreach ($before as $original) {
                // Laravel only accepts class-string method arrays as raw listeners; object arrays
                // must be wrapped into a closure before being re-registered.
                if (is_array($original) && isset($original[0]) && is_object($original[0])) {
                    $callable = $original;
                    $original = static fn (...$args) => $callable(...$args);
                }

                $dispatcher->listen($event, $original);
            }
        }
    }

    /** @param  callable(): mixed  $fn */
    private function withPrependedDeletedListener(callable $listener, callable $fn): mixed
    {
        $dispatcher = PersonalAccessToken::getEventDispatcher();
        $event = 'eloquent.deleted: '.PersonalAccessToken::class;
        $before = $dispatcher->getRawListeners()[$event] ?? [];
        $dispatcher->forget($event);
        $dispatcher->listen($event, $listener);

        foreach ($before as $original) {
            if (is_array($original) && isset($original[0]) && is_object($original[0])) {
                $callable = $original;
                $original = static fn (...$args) => $callable(...$args);
            }

            $dispatcher->listen($event, $original);
        }

        try {
            return $fn();
        } finally {
            $dispatcher->forget($event);

            foreach ($before as $original) {
                if (is_array($original) && isset($original[0]) && is_object($original[0])) {
                    $callable = $original;
                    $original = static fn (...$args) => $callable(...$args);
                }

                $dispatcher->listen($event, $original);
            }
        }
    }

    private function withTemporaryDeletingListener(callable $listener, callable $fn): mixed
    {
        $dispatcher = PersonalAccessToken::getEventDispatcher();
        $event = 'eloquent.deleting: '.PersonalAccessToken::class;
        $before = $dispatcher->getRawListeners()[$event] ?? [];

        $dispatcher->listen($event, $listener);

        try {
            return $fn();
        } finally {
            $dispatcher->forget($event);

            foreach ($before as $original) {
                if (is_array($original) && isset($original[0]) && is_object($original[0])) {
                    $callable = $original;
                    $original = static fn (...$args) => $callable(...$args);
                }

                $dispatcher->listen($event, $original);
            }
        }
    }

    private function oauthReadToken(?\Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser $actor = null): array
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($actor ?? $this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read offline_access');
        $token = $this->exchange($client, $code, $verifier)->assertOk();

        $access = (string) $token->json('access_token');
        [$id] = explode('|', $access, 2);

        return [$client, (int) $id, (string) $token->json('refresh_token')];
    }

    public function test_later_deleting_listener_returning_false_leaves_pat_and_chain_intact(): void
    {
        [$client, $id, $refresh] = $this->oauthReadToken();
        $pat = PersonalAccessToken::query()->findOrFail($id);
        $targetId = (int) $pat->getKey();

        $deleted = $this->withTemporaryDeletingListener(
            static fn (PersonalAccessToken $token): bool => (int) $token->getKey() !== $targetId,
            static fn (): bool => $pat->delete(),
        );

        // 后续 deleting 监听器返回 false：PAT 不得被删除，链路也不得被撤销。
        $this->assertFalse($deleted);
        $this->assertNotNull(PersonalAccessToken::query()->find($targetId));
        $this->refresh($client, $refresh)->assertOk();
    }

    public function test_later_deleting_listener_throwing_aborts_delete_without_revoking_chain(): void
    {
        [$client, $id, $refresh] = $this->oauthReadToken();
        $pat = PersonalAccessToken::query()->findOrFail($id);
        $targetId = (int) $pat->getKey();

        try {
            $this->withTemporaryDeletingListener(
                static function (PersonalAccessToken $token) use ($targetId): void {
                    if ((int) $token->getKey() === $targetId) {
                        throw new \RuntimeException('host observer refused delete');
                    }
                },
                static fn (): bool => $pat->delete(),
            );
            $this->fail('后续 deleting 监听器抛错时 delete() 应抛出而非静默成功。');
        } catch (\RuntimeException $e) {
            $this->assertSame('host observer refused delete', $e->getMessage());
        }

        // 原 PAT 必须仍在，refresh 链保持可用（未被提前撤销）。
        $this->assertNotNull(PersonalAccessToken::query()->find($targetId));
        $this->refresh($client, $refresh)->assertOk();
    }

    public function test_later_deleting_listener_can_still_read_current_pat_before_deletion(): void
    {
        [$client, $id, $refresh] = $this->oauthReadToken();
        $pat = PersonalAccessToken::query()->findOrFail($id);
        $targetId = (int) $pat->getKey();
        $readableFromLaterListener = null;

        $this->withTemporaryDeletingListener(
            static function (PersonalAccessToken $token) use (&$readableFromLaterListener, $targetId): bool {
                if ((int) $token->getKey() === $targetId) {
                    $readableFromLaterListener = PersonalAccessToken::query()->find($targetId);
                }

                return true;
            },
            static fn (): bool => $pat->delete(),
        );

        // 物理删除必须发生在宿主全部 deleting 监听器之后：后续监听器仍能读到当前 PAT。
        $this->assertInstanceOf(PersonalAccessToken::class, $readableFromLaterListener);
        $this->assertNull(PersonalAccessToken::query()->find($targetId));

        // 删除成功后本模块监听器才撤销链路。
        $this->refresh($client, $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }


    /**
     * 临时注册宿主生命周期监听器，结束后按“原始监听器”恢复（getListeners 会返回
     * 已被 Dispatcher 包装的闭包，直接重新 listen 会二次包装导致参数个数错误）。
     *
     * @param  callable(): mixed  $fn
     * @return array{deleting:int, deleted:int}
     */
    private function withPatLifecycleCounters(callable $fn): array
    {
        $dispatcher = PersonalAccessToken::getEventDispatcher();
        $deletingEvent = 'eloquent.deleting: '.PersonalAccessToken::class;
        $deletedEvent = 'eloquent.deleted: '.PersonalAccessToken::class;
        $raw = $dispatcher->getRawListeners();
        $before = [
            $deletingEvent => $raw[$deletingEvent] ?? [],
            $deletedEvent => $raw[$deletedEvent] ?? [],
        ];
        $counts = ['deleting' => 0, 'deleted' => 0];

        $dispatcher->listen($deletingEvent, static function (PersonalAccessToken $token) use (&$counts): void {
            $counts['deleting']++;
        });
        $dispatcher->listen($deletedEvent, static function (PersonalAccessToken $token) use (&$counts): void {
            $counts['deleted']++;
        });

        try {
            $fn();

            return $counts;
        } finally {
            foreach ([$deletingEvent, $deletedEvent] as $event) {
                $dispatcher->forget($event);

                foreach ($before[$event] as $original) {
                    $dispatcher->listen($event, $original);
                }
            }
        }
    }

    public function test_internal_rotation_and_chain_revocation_still_fire_host_pat_lifecycle_listeners(): void
    {
        [$client, $id, $refresh] = $this->oauthReadToken();
        $test = $this;

        // 轮换：内部删除旧 PAT 不得绕过宿主 deleting/deleted observer 或审计监听器。
        $rotation = $this->withPatLifecycleCounters(static fn () => $test->refresh($client, $refresh));
        $this->assertGreaterThan(0, $rotation['deleting'], '轮换不得绕过宿主 deleting 监听器');
        $this->assertGreaterThan(0, $rotation['deleted'], '轮换不得绕过宿主 deleted 监听器');
        $this->assertSame($rotation['deleting'], $rotation['deleted']);

        // 重放旧 refresh：整链撤销同样保留宿主 deleting/deleted 事件。
        $revocation = $this->withPatLifecycleCounters(static fn () => $test->refresh($client, $refresh));
        $this->assertGreaterThan(0, $revocation['deleting'], '链撤销不得绕过宿主 deleting 监听器');
        $this->assertGreaterThan(0, $revocation['deleted'], '链撤销不得绕过宿主 deleted 监听器');
        $this->assertSame($revocation['deleting'], $revocation['deleted']);
        $this->assertNull(PersonalAccessToken::query()->find($id));
    }

}
