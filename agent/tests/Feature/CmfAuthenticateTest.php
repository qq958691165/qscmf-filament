<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Mcp\Tools\CmfAuthenticate;
use Quansitech\Cmf\Agent\Support\CmfAgentToolCatalog;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * cmf_authenticate 的三条路径：有权限的令牌必须得到 authorized:true，
 * 有令牌但角色不允许必须是 403（绝不引导重新授权），无令牌才给设备授权指引。
 * 官方脚本 agent-connect.py 靠这里的状态判断下一步，所以三态都要锁住。
 */
final class CmfAuthenticateTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';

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
        $app['config']->set('cmf-agent.oauth.device_poll_interval_seconds', 1);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new \ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', (array) $user->abilities, true));
    }

    /** a) 设备授权令牌 + Manage:AgentToken：200，authorized:true，tool_count 等于当前可用工具数。 */
    public function test_a_device_token_with_manage_agent_token_reports_authorized_with_the_live_tool_count(): void
    {
        $actor = $this->actor();
        $token = $this->deviceToken($actor);

        $payload = $this->mcpPayload($this->authenticate($token)->assertOk());

        $this->assertTrue($payload['authorized'] ?? null, '官方脚本需要 authorized:true 才会继续列工具');
        $this->assertArrayNotHasKey('error', $payload);
        $this->assertArrayNotHasKey('authorization', $payload);
        $expected = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
        $this->assertNotEmpty($expected);
        $this->assertSame(count($expected), $payload['tool_count'] ?? null);
        $this->assertSame(count(CmfAgentToolCatalog::available()), $payload['tool_count']);
    }

    /** b) 有效令牌但角色不允许：经 MCP 路由 403，且不引导重新授权。 */
    public function test_a_valid_token_without_manage_agent_token_is_forbidden_and_not_told_to_authorize_again(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('CMF agent', [])->plainTextToken;
        $actor->update(['abilities' => []]);

        $this->authenticate($token)
            ->assertForbidden()
            ->assertJsonPath('error', 'insufficient_permissions');

        $body = (string) $this->authenticate($token)->getContent();
        $this->assertStringNotContainsString('device_authorization_endpoint', $body);
        $this->assertStringNotContainsString('oauth/device/code', $body);
    }

    /** b') 同口径的兜底分支：绕过 EnforceMcpAccess 直接调用工具方法时也不给重新授权指引。 */
    public function test_the_tool_fallback_branch_reports_insufficient_permissions_without_device_instructions(): void
    {
        $actor = $this->actor();
        $plain = $actor->createToken('CMF agent', [])->plainTextToken;
        $actor->update(['abilities' => []]);

        $payload = $this->callToolDirectly($actor, $plain);

        $this->assertFalse($payload['authorized'] ?? null);
        $this->assertSame('insufficient_permissions', $payload['error'] ?? null);
        $this->assertArrayNotHasKey('authorization', $payload);
        $this->assertStringContainsString('Do not authorize again', (string) ($payload['next_step'] ?? ''));
    }

    /** c) 无令牌：保持 authorized:false 与设备授权指引。 */
    public function test_an_anonymous_call_keeps_the_device_authorization_instructions(): void
    {
        $payload = $this->mcpPayload($this->authenticate(null)->assertOk());

        $this->assertFalse($payload['authorized'] ?? null);
        $this->assertArrayNotHasKey('error', $payload);
        $this->assertSame('device_authorization', $payload['authorization']['method'] ?? null);
        $this->assertStringContainsString('/oauth/device/code', (string) ($payload['authorization']['device_authorization_endpoint'] ?? ''));
        $this->assertStringContainsString('/oauth/device', (string) ($payload['authorization']['verification_endpoint'] ?? ''));
    }

    /** 有权限时兜底分支同样给出 authorized:true，而不是走到“没授权”分支。 */
    public function test_the_tool_fallback_branch_also_reports_authorized_for_a_permitted_person(): void
    {
        $actor = $this->actor();
        $plain = $actor->createToken('CMF agent', [])->plainTextToken;

        $payload = $this->callToolDirectly($actor, $plain);

        $this->assertTrue($payload['authorized'] ?? null);
        $this->assertSame(count(CmfAgentToolCatalog::available()), $payload['tool_count'] ?? null);
    }

    private function authenticate(?string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'cmf_authenticate', 'arguments' => (object) []],
        ], array_filter([
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => $token === null ? null : 'Bearer '.$token,
        ], static fn (?string $value): bool => $value !== null));
    }

    /**
     * 直接调用工具方法，绕过 MCP 中间件：模拟只经过路由、没有 EnforceMcpAccess 的情形，
     * 用来锁住工具自身的兜底分支。
     *
     * @return array<string, mixed>
     */
    private function callToolDirectly(TestUser $actor, string $plain): array
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('sanctum');
        $token = PersonalAccessToken::findToken($plain);
        $this->assertInstanceOf(PersonalAccessToken::class, $token);
        $actor->withAccessToken($token);
        $this->app['auth']->guard('sanctum')->setUser($actor);
        $this->assertSame($token, AgentTool::accessToken());

        $response = (new CmfAuthenticate)->handle(new Request([]));
        $this->assertInstanceOf(ResponseFactory::class, $response);

        $payload = json_decode((string) $response->responses()->first()->content(), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    /** 走真实的设备授权流程拿到令牌，与官方脚本拿到的形态完全一致。 */
    private function deviceToken(TestUser $actor): string
    {
        $client = $this->postJson('/oauth/register', [
            'client_name' => 'Device Client',
            'grant_types' => [self::DEVICE_GRANT, 'refresh_token'],
            'response_types' => [],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();

        $device = $this->postJson('/oauth/device/code', [
            'client_id' => $client['client_id'],
            'scope' => 'read write offline_access',
        ])->assertOk()->json();

        $this->actingAs($actor, 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        return (string) $this->postJson('/oauth/token', [
            'grant_type' => self::DEVICE_GRANT,
            'client_id' => $client['client_id'],
            'device_code' => $device['device_code'],
        ])->assertOk()->json('access_token');
    }

    private function actor(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Test actor',
            'email' => 'actor'.uniqid().'@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
    }
}
