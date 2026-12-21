<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * End-to-end OAuth 2.1 authorization-code + PKCE flow over the real HTTP routes:
 * register a client, consent, exchange the code, use the token on /mcp, rotate,
 * detect refresh reuse and revoke.
 */
final class OAuthFlowTest extends TestCase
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

    public function test_full_authorization_code_flow_with_pkce_refresh_and_revocation(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read offline_access', 'state-123'))
            ->assertOk()
            ->assertSee('Test actor')
            ->assertSee('actor@example.test')
            ->assertSee(__('What this allows'), false)
            ->assertSee(__('Act as you'), false)
            ->assertDontSee(__('Read access'), false)
            ->assertDontSee(__('Write access'), false)
            ->assertDontSee('registered_test_tool');

        $code = $this->approve($client, $challenge, 'read offline_access', 'state-123');

        $token = $this->exchange($client, $code, $verifier);
        $token->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in', 'scope']);
        $this->assertStringContainsString('read', (string) $token->json('scope'));
        $this->assertStringContainsString('offline_access', (string) $token->json('scope'));

        $access = (string) $token->json('access_token');
        $refresh = (string) $token->json('refresh_token');

        // 令牌不再按 scope 收窄：当前角色允许的读写工具都在清单里。
        $this->mcp($access)->assertOk()
            ->assertJsonFragment(['name' => 'registered_test_tool'])
            ->assertJsonFragment(['name' => 'writing_test_tool']);

        $rotated = $this->refresh($client, $refresh)->assertOk();
        $access2 = (string) $rotated->json('access_token');
        $refresh2 = (string) $rotated->json('refresh_token');
        $this->assertNotSame($access, $access2);
        $this->assertNotSame($refresh, $refresh2);

        // Rotation revokes the previous access token.
        $this->mcp($access)->assertUnauthorized();
        $this->mcp($access2)->assertOk();

        // Reusing the rotated refresh token is reuse detection: whole chain is revoked.
        $this->refresh($client, $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcp($access2)->assertUnauthorized();

        // RFC 7009 revocation always answers 200.
        $this->postJson('/oauth/revoke', ['token' => $access2, 'client_id' => $client['client_id']])->assertOk()->assertContent('');
    }

    public function test_replayed_authorization_code_revokes_the_token_it_issued(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read', 'st');

        $first = $this->exchange($client, $code, $verifier)->assertOk();
        $access = (string) $first->json('access_token');
        $this->mcp($access)->assertOk();

        $this->exchange($client, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcp($access)->assertUnauthorized();
    }

    public function test_denying_consent_returns_access_denied(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $response = $this->post('/oauth/authorize', [
            'decision' => 'deny',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ])->assertRedirect();

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertSame('st', $query['state'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
    }

    public function test_read_scope_without_offline_access_issues_no_refresh_token(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge, 'read', null);
        $token = $this->exchange($client, $code, $verifier)->assertOk();

        $this->assertNull($token->json('refresh_token'));
        $this->mcp((string) $token->json('access_token'))->assertOk();
    }

    public function test_metadata_endpoints_describe_resource_and_authorization_server(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers.0', url('/'));

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('issuer', url('/'))
            ->assertJsonPath('code_challenge_methods_supported.0', 'S256')
            ->assertJsonFragment(['grant_types_supported' => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code']])
            ->assertJsonPath('device_authorization_endpoint', url('/oauth/device/code'));
    }

    /**
     * 授权同意页是模块自带视图：文案走 resources/lang/zh_CN.json 中文化，
     * 但提交的 scope / decision 必须还是协议原值。
     */
    public function test_consent_screen_is_chinese_while_the_form_values_stay_protocol_values(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read write offline_access', 'zh-1'))
            ->assertOk()
            ->assertSee(__('Authorize :client', ['client' => 'Test Client']), false)
            ->assertSee(__('What this allows'), false)
            ->assertSee(__('Act as you'), false)
            ->assertSee(__('Offline access'), false)
            ->assertSee(__('Deny'), false)
            ->assertSee(__('Authorize'), false)
            // 同意页不再展示读写分开授权：没有 read/write 权限块。
            ->assertDontSee(__('Read access'), false)
            ->assertDontSee(__('Write access'), false)
            // 协议字段不翻译：隐藏域与决策按钮仍是原值。
            ->assertSee('name="scope" value="read write offline_access"', false)
            ->assertSee('name="decision" value="approve"', false)
            ->assertDontSee('name="allow_all"', false)
            ->assertDontSee('name="tools[]"', false);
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
    private function authorizeUrl(array $client, string $challenge, string $scope, ?string $state): string
    {
        $query = [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
        ];

        if ($state !== null) {
            $query['state'] = $state;
        }

        return '/oauth/authorize?'.http_build_query($query);
    }

    /** @param  array<string, mixed>  $client */
    private function approve(array $client, string $challenge, string $scope, ?string $state): string
    {
        $consent = $this->get($this->authorizeUrl($client, $challenge, $scope, $state))->assertOk();

        $payload = [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'state' => $state,
            ...$this->consentNonceField($consent),
        ];

        $response = $this->post('/oauth/authorize', $payload)->assertRedirect();
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertArrayNotHasKey('error', $query);
        $this->assertArrayHasKey('code', $query);

        if ($state !== null) {
            $this->assertSame($state, $query['state'] ?? null);
        }

        return (string) $query['code'];
    }

    /** @param  array<string, mixed>  $client */
    private function exchange(array $client, string $code, string $verifier, ?string $redirectUri = null): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'redirect_uri' => $redirectUri ?? $client['redirect_uris'][0],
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

    private function actor(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Test actor',
            'email' => 'actor@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
    }

    /**
     * 业务调用统一走四个固定入口：tools/list 不再暴露业务工具，所以清单与调用
     * 都经 cmf_list_tools / cmf_call_tool，答案再被整理成原来的形状。
     */
    private function mcp(?string $token = null, ?string $tool = null, array $arguments = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        if ($token === null) {
            return $this->postJson('/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'cmf_list_tools', 'arguments' => (object) []],
            ], ['Accept' => 'application/json, text/event-stream']);
        }

        return $tool === null
            ? $this->listMcpTools($token)
            : $this->callMcpTool($token, $tool, $arguments);
    }
}
