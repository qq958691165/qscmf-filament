<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\Livewire;
use Packstub\FilamentAgents\Pages\AgentAccess;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Pages\AgentGuide;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Agent 接入说明页验证：
 *
 * 1. /admin/agent-guide 路由、菜单入口与可访问性保持不变；正文改为与公开页
 *    /agent-connect 共用同一份 partial 与同一份 ConnectInstructions 视图数据。
 * 2. 两页关键内容逐项一致；维护态/租户态也随同一份数据同步降级。
 * 3. 面板页仍走登录中间件；共享正文不暴露工具清单，授权区只展示当前账号自己的数据。
 * 4. 手动令牌页彻底移除，遗留 livewire 组件与旧配置都不能把它带回来。
 */
final class AgentGuidePageTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), SanctumServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new \ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://filament.example.test');
        $app['config']->set('cmf-agent.public_url', null);
        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('cmf-agent.agent_access', true);
        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.mcp.path', 'mcp');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    // ---------------------------------------------------------------
    // 路由、入口与共享内容
    // ---------------------------------------------------------------

    public function test_guide_page_route_is_registered_and_reachable(): void
    {
        $this->assertTrue(Route::has('filament.admin.pages.agent-guide'));
        $this->assertTrue(AgentGuide::canAccess());

        $this->actingAs($this->actor(), 'web');
        $this->get('/admin/agent-guide')->assertOk();
    }

    /** 两页关键内容必须逐项一致：同一份 partial、同一份数据，不能各写一套。 */
    public function test_guide_page_shares_the_public_connect_content(): void
    {
        $this->actingAs($this->actor(), 'web');

        $public = $this->get('/agent-connect')->assertOk()->getContent();
        $guide = $this->get('/admin/agent-guide')->assertOk()->getContent();

        foreach ([
            __('Agent connection guide'),
            __('Copy one line below and hand it to your agent. It then connects to this assistant on its own and works as you, inside your role.'),
            __('MCP server URL'),
            __('Claude Code: one command'),
            __('Any agent: one sentence'),
            __('What happens next'),
            __('The grant is limited to those scopes and the tools your role allows at confirmation; later role reductions still apply, while tools newly allowed by a role expansion require a new authorization. You can revoke it at any time.'),
            __('This connection guide contains no account data and is safe to share.'),
            'id="claude-command"',
            'id="agent-prompt"',
            'data-copy="claude-command"',
            'data-copy="agent-prompt"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $public, $needle.' is missing on /agent-connect');
            $this->assertStringContainsString($needle, $guide, $needle.' is missing on /admin/agent-guide');
        }

        foreach ([$public, $guide] as $content) {
            $this->assertStringNotContainsString('角色变化会在后续使用时生效', $content);
        }
    }

    /** 数据也必须是同一份：公开页与面板页都从 ConnectInstructions::viewData() 取。 */
    public function test_guide_uses_the_shared_connect_view_data(): void
    {
        $data = ConnectInstructions::viewData();

        $this->assertArrayHasKey('enabled', $data);
        $this->assertArrayHasKey('tenantScoped', $data);
        $this->assertSame('https://filament.example.test/mcp', $data['mcpUrl']);

        $this->actingAs($this->actor(), 'web');

        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee($data['mcpUrl'], false)
            ->assertSee(e($data['command']), false)
            ->assertSee(e($data['prompt']), false)
            ->assertDontSee(__('Current tool inventory'), false);
    }

    /** 包内 config 不再暴露任何"恢复手动令牌页"的开关。 */
    public function test_config_no_longer_exposes_a_manual_token_switch(): void
    {
        $config = require __DIR__.'/../../config/cmf-agent.php';

        $this->assertIsArray($config);
        $this->assertArrayNotHasKey('manual_tokens', $config);
        $this->assertNull(config('cmf-agent.manual_tokens'));
    }

    public function test_manual_token_page_is_never_registered(): void
    {
        $this->assertFalse(Route::has('filament.admin.pages.agent-access'));
        $this->assertTrue(Route::has('filament.admin.pages.agent-guide'));

        // 缓存路由残留：默认用户与持有权限的用户都被 404 兜底拒绝。
        $this->actingAs($this->actor(), 'web');
        $this->get('/admin/agent-access')->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->privilegedActor(), 'web');
        $this->get('/admin/agent-access')->assertNotFound();
    }

    /**
     * 旧配置遗留：宿主 .env / 旧 config 里还写着 CMF_AGENT_MANUAL_TOKENS=true 时，
     * 页面同样不能恢复——代码已不读该键，注册与授权两条路都不认它。
     */
    public function test_legacy_manual_tokens_config_cannot_bring_the_page_back(): void
    {
        $this->app['config']->set('cmf-agent.manual_tokens', true);

        $this->assertFalse(Route::has('filament.admin.pages.agent-access'));

        $this->actingAs($this->actor(), 'web');
        $this->assertFalse(AgentAccess::canAccess());
        $this->get('/admin/agent-access')->assertNotFound();
        Livewire::test(AgentAccess::class)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->privilegedActor(), 'web');
        $this->assertFalse(AgentAccess::canAccess());
        $this->get('/admin/agent-access')->assertNotFound();
        Livewire::test(AgentAccess::class)->assertForbidden();

        // 说明页不受旧配置影响，仍渲染共享的公开接入说明。
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('What happens next'), false);
    }

    /**
     * 手动令牌页不注册时，共享 ability 必须被钉在恒拒的 MANUAL_TOKEN_PAGE：
     * 否则 Agents::allows(null) 无条件为 true，残留的 Livewire 组件会给任何面板用户造令牌；
     * 钉 MANAGE_TOKENS 又会放过持有权限的人，所以只能钉一个永远拒绝的 ability。
     */
    public function test_stale_manual_token_component_is_denied_even_with_manage_tokens(): void
    {
        $this->actingAs($this->actor(), 'web');
        $this->assertFalse(AgentAccess::canAccess());

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->privilegedActor(), 'web');
        $this->assertFalse(AgentAccess::canAccess());
    }

    /** 真实发送 Livewire 请求（不是只测 canAccess）：组件已不存在可用的挂载路径。 */
    public function test_manual_token_component_cannot_be_mounted_at_all(): void
    {
        $this->actingAs($this->privilegedActor(), 'web');

        Livewire::test(AgentAccess::class)->assertForbidden();
    }

    // ---------------------------------------------------------------
    // 四个开关各自的维护态：与公开页同步，仍可访问但不含地址与复制文案
    // ---------------------------------------------------------------

    public function test_guide_shows_maintenance_notice_when_oauth_disabled(): void
    {
        config(['cmf-agent.oauth.enabled' => false]);
        $this->actingAs($this->actor(), 'web');

        $this->assertGuideMaintenanceState();
    }

    public function test_guide_shows_maintenance_notice_when_agent_access_disabled(): void
    {
        config(['cmf-agent.agent_access' => false]);
        $this->actingAs($this->actor(), 'web');

        $this->assertGuideMaintenanceState();
    }

    public function test_guide_shows_maintenance_notice_when_mcp_endpoint_disabled(): void
    {
        config(['cmf-agent.enable_packstub_mcp' => false]);
        $this->actingAs($this->actor(), 'web');

        $this->assertGuideMaintenanceState();
    }

    public function test_guide_shows_maintenance_notice_when_packstub_mcp_switch_disabled(): void
    {
        config(['packstub-agents.mcp.enabled' => false]);
        $this->actingAs($this->actor(), 'web');

        $this->assertGuideMaintenanceState();
    }

    /** 租户分段地址同样同步降级：面板页也不展示带 {tenant} 的假地址。 */
    public function test_guide_hides_address_when_path_is_tenant_scoped(): void
    {
        config(['packstub-agents.mcp.path' => 'mcp/{tenant}']);
        $this->actingAs($this->actor(), 'web');
        foreach (['en', 'zh_CN'] as $locale) {
            $this->app->setLocale($locale);
            $data = ConnectInstructions::viewData();
            $this->assertTrue($data['tenantScoped']);
            $this->assertNull($data['mcpUrl']);
            $this->assertNull($data['command']);
            $this->assertNull($data['prompt']);

            $this->withServerVariables(['HTTP_HOST' => 'evil.example.test'])
                ->withHeader('X-Forwarded-Host', 'evil.example.test')
                ->withHeader('X-Forwarded-Proto', 'http')
                ->get('/admin/agent-guide?tenant=forged-workspace&url=https://evil.example.test/mcp')
                ->assertOk()
                ->assertSee($locale === 'zh_CN' ? '此部署需要工作区专属接入配置' : 'This deployment needs workspace-specific connection settings', false)
                ->assertSee(__('The MCP address contains a workspace identifier, so this page does not provide a ready-to-use address or connection command. Contact an administrator to confirm whether this deployment supports workspace MCP access and obtain verified settings; do not replace or guess the workspace identifier yourself.'), false)
                ->assertDontSee(__('Connect from inside the panel'), false)
                ->assertDontSee(__('This deployment gives every workspace its own address, so there is no single public one. Sign in to the panel and copy the address for your workspace from the agent guide page.'), false)
                ->assertDontSee('https://filament.example.test/mcp', false)
                ->assertDontSee('forged-workspace', false)
                ->assertDontSee('evil.example.test', false)
                ->assertDontSee('{tenant}', false)
                ->assertDontSee('claude mcp add', false)
                ->assertDontSee('id="claude-command"', false)
                ->assertDontSee('id="agent-prompt"', false)
                ->assertDontSee('data-copy=', false);
        }
    }

    /** 正文不再带工具清单：即使持有 Manage:AgentToken 也不在说明页泄露。 */
    public function test_guide_never_exposes_tool_inventory_even_with_manage_tokens(): void
    {
        $actor = $this->actor();
        $actor->update(['abilities' => ['manage_agent_tokens']]);
        $this->actingAs($actor, 'web');

        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('What happens next'), false)
            ->assertDontSee(__('Current tool inventory'), false)
            ->assertDontSee('registered_test_tool', false);
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    private function assertGuideMaintenanceState(): void
    {
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('Agent MCP is not enabled yet'), false)
            ->assertDontSee('claude mcp add', false)
            ->assertDontSee('data-copy=', false);
    }

    /** @param list<string> $abilities */
    private function actor(string $email = 'guide@example.test', array $abilities = []): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Guide actor',
            'email' => $email,
            'password' => 'test-only',
            'abilities' => $abilities,
        ]);
    }

    private function privilegedActor(): TestUser
    {
        return $this->actor('guide-privileged@example.test', ['manage_agent_tokens']);
    }
}
