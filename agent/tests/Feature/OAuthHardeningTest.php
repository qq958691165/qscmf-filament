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
    private function withTemporaryDeletingListener(callable $listener, callable $fn): mixed
    {
        $dispatcher = PersonalAccessToken::getEventDispatcher();
        $event = 'eloquent.deleting: '.PersonalAccessToken::class;
        $before = $dispatcher->getListeners($event);

        $dispatcher->listen($event, $listener);

        try {
            return $fn();
        } finally {
            $dispatcher->forget($event);

            foreach ($before as $original) {
                $dispatcher->listen($event, $original);
            }
        }
    }

    private function oauthReadToken(): array
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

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
