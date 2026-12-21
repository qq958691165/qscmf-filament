<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\SanctumServiceProvider;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\VendorWriteTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 业务工具直接继承 vendor 的 Packstub\Agents\Mcp\AgentTool 时，包装层
 * ProtectedAgentTool 不能把 vendor 的令牌形态拦截带进 CMF 入口：
 * 旧形态下 read 令牌看不见写工具（AgentTool::tokenRefusal() 要求 write 能力，
 * 且 tool:{name} 逐工具点名），而 CMF 现在的口径是令牌只证明身份。
 */
final class VendorToolWrappingTest extends TestCase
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
        $app['config']->set('packstub-agents.mcp.enabled', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new \ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();
        // config('cmf-agent.tools') 只接受 CmfAgentTool 子类；直接继承 vendor AgentTool 的
        // 业务工具按 vendor 自己的入口登记，四个固定入口再从 AgentsManager 现算清单。
        Agents::useTools([VendorWriteTestTool::class]);
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', (array) $user->abilities, true));
    }

    /** 前提：vendor 基类自己确实会按 read/write 拦截——这就是要跳过的那一层。 */
    public function test_the_vendor_base_class_still_refuses_a_read_token_on_its_own(): void
    {
        $actor = $this->actor();
        $plain = $actor->createToken('Read', ['read'])->plainTextToken;
        $this->actingAsWithToken($actor, $plain);

        $this->assertNotNull(app(VendorWriteTestTool::class)->tokenRefusal(), 'vendor 基类对 read 令牌应拒绝写工具');
    }

    /** 经 CMF 入口时不受该拦截影响：read 令牌照样看得见、调得动这个写工具。 */
    public function test_a_vendor_based_tool_is_available_through_the_cmf_entry_points(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;

        $this->assertContains('vendor_write_test_tool', $this->mcpToolNames($this->listMcpTools($token)->assertOk()));
        $this->getSchema($token, 'vendor_write_test_tool')
            ->assertOk()
            ->assertJsonPath('result.found', true)
            ->assertJsonPath('result.tool.name', 'vendor_write_test_tool');
        $this->callMcpTool($token, 'vendor_write_test_tool', [])
            ->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.content.0.text', '{"saved":true}');
    }

    /** 角色层仍然生效：失去 Manage:AgentToken 后同一个令牌立刻 403。 */
    public function test_the_role_layer_still_applies_to_vendor_based_tools(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $this->listMcpTools($token)->assertOk();
        $actor->update(['abilities' => []]);

        $this->callMcpTool($token, 'vendor_write_test_tool', [])
            ->assertForbidden()
            ->assertJsonPath('error', 'insufficient_permissions');
    }

    private function actingAsWithToken(TestUser $actor, string $plain): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('sanctum');
        $token = \Laravel\Sanctum\PersonalAccessToken::findToken($plain);
        $this->assertNotNull($token);
        $actor->withAccessToken($token);
        $this->app['auth']->guard('sanctum')->setUser($actor);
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
