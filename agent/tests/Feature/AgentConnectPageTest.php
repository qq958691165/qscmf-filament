<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 公开接入说明页（GET /agent-connect）：
 *
 * 1. 匿名可访问，展示真实 MCP 地址与两种可复制文案（Claude Code 一条命令、
 *    给 agent 的固定中文提示词）。
 * 2. noindex + no-store：能被转发，但不进搜索引擎、开关切换立即生效。
 * 3. 四个开关任一关闭时仍 200 维护态；地址带 {tenant} 时隐藏并准确说明部署限制。
 * 4. 地址只由部署配置拼出：伪造 Host / X-Forwarded-Host / 查询参数都改不了它。
 * 5. 页面上没有账户数据、工具清单——任何拿到链接的人看到的都是同一份公开信息。
 */
final class AgentConnectPageTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://filament.example.test');
        $app['config']->set('cmf-agent.public_url', null);
        $app['config']->set('cmf-agent.agent_access', true);
        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.mcp.path', 'mcp');
        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('cmf-agent.tools', [RegisteredTestTool::class]);
    }

    public function test_public_page_is_reachable_without_signing_in(): void
    {
        $this->assertTrue(Route::has('cmf-agent.connect'));

        $response = $this->get('/agent-connect')
            ->assertOk()
            ->assertSee('https://filament.example.test/mcp', false)
            ->assertSee(e(ConnectInstructions::claudeCommand()), false)
            ->assertSee('完整读一遍公开文档 https://filament.example.test/agent-connect', false)
            ->assertDontSee('/admin/login', false);

        // 公开页是唯一完整接入文档：固定入口、设备授权、官方脚本、凭证与错误处理都要在页面上。
        $response->assertSee('https://filament.example.test/agent-connect/script.py', false)
            ->assertSee('https://filament.example.test/oauth/device/code', false)
            ->assertSee('https://filament.example.test/oauth/device', false)
            ->assertSee('https://filament.example.test/oauth/token', false)
            ->assertSee('cmf_list_tools', false)
            ->assertSee('cmf_get_tool_schema', false)
            ->assertSee('cmf_call_tool', false)
            ->assertSee('urn:ietf:params:oauth:grant-type:device_code', false)
            ->assertSee('authorization_pending', false)
            ->assertSee('cmf-agent-credentials.json', false)
            ->assertSee('HTTP 401', false)
            ->assertSee('HTTP 403', false);

        // 可复制内容都要能选中复制：目标元素与复制按钮都存在。
        $response->assertSee('id="claude-command"', false)
            ->assertSee('id="agent-prompt"', false)
            ->assertSee('data-copy="claude-command"', false)
            ->assertSee('data-copy="agent-prompt"', false)
            ->assertSee('data-copy="agent-script-command"', false);
    }

    public function test_official_script_is_served_for_download(): void
    {
        $this->assertTrue(Route::has('cmf-agent.connect.script'));

        $response = $this->get('/agent-connect/script.py')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertHeader('Content-Type', 'text/x-python; charset=UTF-8');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $source = (string) $response->getContent();
        // 官方脚本要独立完成检查、设备授权、轮询、凭证保存与刷新，不能只做一半。
        foreach (['device_authorization', 'urn:ietf:params:oauth:grant-type:device_code', 'authorization_pending',
            'cmf_authenticate', 'cmf_list_tools', 'cmf_get_tool_schema', 'cmf_call_tool', 'refresh_token', 'S_IRUSR'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        // 端点只能来自站点发布的标准元数据，不能写死；凭证也不能被打印出来。
        $this->assertStringContainsString('/.well-known/oauth-authorization-server', $source);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource', $source);
        $this->assertStringNotContainsString('/oauth/device/code', $source);
        $this->assertStringNotContainsString('filament.example.test', $source);
        $this->assertStringNotContainsString('print(access_token', $source);
        $this->assertStringNotContainsString('print(refresh_token', $source);
    }

    public function test_public_page_is_not_indexed_and_not_cached(): void
    {
        $response = $this->get('/agent-connect')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('<meta name="robots" content="noindex">', false);

        // Symfony 会给非 public 响应补上 private，这里只锁定 no-store 这一层语义。
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    // ---------------------------------------------------------------
    // 四个开关各自的维护态：仍然 200，不暴露地址与复制文案
    // ---------------------------------------------------------------

    public function test_page_shows_maintenance_notice_when_oauth_disabled(): void
    {
        config(['cmf-agent.oauth.enabled' => false]);

        $this->assertMaintenanceState();
    }

    public function test_page_shows_maintenance_notice_when_agent_access_disabled(): void
    {
        config(['cmf-agent.agent_access' => false]);

        $this->assertMaintenanceState();
    }

    public function test_page_shows_maintenance_notice_when_mcp_endpoint_disabled(): void
    {
        config(['cmf-agent.enable_packstub_mcp' => false]);

        $this->assertMaintenanceState();
    }

    public function test_page_shows_maintenance_notice_when_packstub_mcp_switch_disabled(): void
    {
        config(['packstub-agents.mcp.enabled' => false]);

        $this->assertMaintenanceState();
    }

    /** 维护态是 200 而不是 404：链接可以长期转发，开启后刷新即可用。 */
    private function assertMaintenanceState(): void
    {
        $this->get('/agent-connect')
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee(__('An administrator has to enable agent access for this deployment. This link can be shared now and starts working as soon as it is on; refresh the page afterwards.'), false)
            ->assertDontSee('https://filament.example.test/mcp', false)
            ->assertDontSee('claude mcp add', false)
            ->assertDontSee('data-copy=', false);
    }

    public function test_tenant_scoped_path_hides_the_address_and_copy_blocks(): void
    {
        config(['packstub-agents.mcp.path' => 'mcp/{tenant}']);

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
                ->get('/agent-connect?tenant=forged-workspace&url=https://evil.example.test/mcp')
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

    // ---------------------------------------------------------------
    // 地址只认部署配置
    // ---------------------------------------------------------------

    public function test_forged_host_headers_and_query_cannot_change_the_address(): void
    {
        $this->withServerVariables(['HTTP_HOST' => 'evil.example.test'])
            ->withHeader('X-Forwarded-Host', 'evil.example.test')
            ->withHeader('X-Forwarded-Proto', 'http')
            ->get('https://evil.example.test/agent-connect?url=https://evil.example.test/mcp&tenant=other')
            ->assertOk()
            ->assertSee('https://filament.example.test/mcp', false)
            ->assertDontSee('evil.example.test', false);
    }

    public function test_configured_public_url_wins_over_app_url(): void
    {
        config(['cmf-agent.public_url' => 'https://agents.example.test/']);

        $this->get('/agent-connect')
            ->assertOk()
            ->assertSee('https://agents.example.test/mcp', false)
            ->assertDontSee('filament.example.test', false);
    }

    /**
     * 页面是给"还没有后台账号或不在后台里"的人看的：不能带任何账户数据或工具清单，
     * 否则转发出去就泄露了当前角色能用的能力。
     */
    public function test_page_carries_no_account_or_tool_inventory_data(): void
    {
        $this->get('/agent-connect')
            ->assertOk()
            ->assertDontSee('registered_test_tool', false)
            ->assertDontSee(__('Current tool inventory'), false)
            ->assertDontSee('@example.test', false);
    }

    /** 提示词固定中文：宿主 locale 默认 en 时，复制走的这段也必须还是中文。 */
    public function test_agent_prompt_stays_chinese_under_another_locale(): void
    {
        $this->app->setLocale('en');

        $this->get('/agent-connect')
            ->assertOk()
            ->assertSee('完整读一遍公开文档 https://filament.example.test/agent-connect', false)
            ->assertSee('不要把凭证贴进聊天', false)
            ->assertSee('HTTP 403 表示当前身份没有该权限', false)
            ->assertSee('只有在确实拿到当前用户的工具清单、并完成双方约定的只读验证之后，才能报告接入成功', false);
    }

    /**
     * 公开页提示词要能被低能力模型照着执行：编号步骤、明确禁止项、成功条件与错误分支。
     */
    public function test_public_prompt_is_strict_and_operation_oriented(): void
    {
        $prompt = ConnectInstructions::publicPrompt();

        for ($step = 1; $step <= 10; $step++) {
            $this->assertStringContainsString($step.'. ', $prompt, '提示词必须保留第 '.$step.' 步的编号');
        }

        foreach ([
            'https://filament.example.test/agent-connect',
            'https://filament.example.test/agent-connect/script.py',
            '不要猜', '不要自己写 OAuth 流程', '不要占用 localhost 回调端口', '不要向用户索取或复述密码',
            'cmf_authenticate', 'cmf_list_tools', 'cmf_get_tool_schema', 'cmf_call_tool',
            '写操作超时或结果不明时，先重新读取状态再决定是否重试',
            '只有 HTTP 401 才重跑官方脚本', 'HTTP 403 表示当前身份没有该权限',
            '才能报告接入成功',
        ] as $needle) {
            $this->assertStringContainsString($needle, $prompt);
        }

        // 提示词不重复维护协议：不出现端点细节与 scope 名称。
        $this->assertStringNotContainsString('/oauth/device/code', $prompt);
        $this->assertStringNotContainsString('offline_access', $prompt);
        $this->assertStringNotContainsString('PKCE', $prompt);
    }
}
