<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * RFC 9728 discovery at the MCP edge: the first 401 (and any 403) must carry a
 * WWW-Authenticate pointing at the protected-resource metadata, whose nested
 * path follows the MCP resource path. DCR being off must not advertise a
 * registration endpoint.
 */
final class OAuthDiscoveryTest extends TestCase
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

    public function test_first_unauthenticated_mcp_call_advertises_the_metadata_link(): void
    {
        // 初始化与固定入口不需要凭证；业务调用缺凭证时才返回 401 并带上发现信息。
        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'cmf_list_tools', 'arguments' => []],
        ], ['Accept' => 'application/json, text/event-stream']);

        $response->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token')
            ->assertJsonPath('oauth.grant_type', 'urn:ietf:params:oauth:grant-type:device_code')
            ->assertJsonPath('oauth.device_authorization_endpoint', url('/oauth/device/code'))
            ->assertJsonPath('oauth.verification_endpoint', url('/oauth/device'))
            ->assertJsonPath('oauth.token_endpoint', url('/oauth/token'));

        $challenge = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata=', $challenge);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource/mcp', $challenge);
    }

    public function test_system_entry_points_answer_without_a_credential(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], [
            'Accept' => 'application/json, text/event-stream',
        ])->assertOk()->assertJsonPath('result.tools.0.name', 'cmf_authenticate')->assertJsonCount(4, 'result.tools');

        $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'cmf_authenticate', 'arguments' => []],
        ], ['Accept' => 'application/json, text/event-stream'])
            ->assertOk()
            ->assertJsonPath('result.isError', false);
    }

    public function test_mcp_get_is_405(): void
    {
        $this->get('/mcp')->assertStatus(405);
    }

    public function test_forbidden_mcp_call_also_advertises_the_metadata_link(): void
    {
        // A valid token whose holder no longer has Manage:AgentToken is authenticated
        // but refused 403 by the authorization gate; the challenge must still be set.
        // (令牌里有没有 read/write 不再影响判定，所以这里用当前角色失权来触发 403。)
        $actor = $this->actor();
        $token = $actor->createToken('empty', [])->plainTextToken;
        $actor->update(['abilities' => []]);

        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'cmf_list_tools', 'arguments' => []],
        ], [
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => 'Bearer '.$token,
        ]);

        $response->assertForbidden()->assertJsonPath('error', 'insufficient_permissions');

        $challenge = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('resource_metadata=', $challenge);
    }

    public function test_protected_resource_metadata_nested_path_follows_the_mcp_path(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'));

        $this->getJson('/.well-known/oauth-protected-resource')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'));
    }

    public function test_authorization_server_omits_registration_when_dcr_is_off(): void
    {
        config(['cmf-agent.oauth.dynamic_client_registration' => false]);

        $json = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();

        $this->assertArrayNotHasKey('registration_endpoint', $json);
        $this->assertSame(url('/oauth/token'), $json['token_endpoint']);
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
}
