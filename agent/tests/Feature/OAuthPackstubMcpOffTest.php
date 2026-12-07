<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 发布阻断1回归：Packstub 真实 MCP 关闭时（即使 CMF 侧 enable_packstub_mcp 为真），
 * OAuth 路由与发现端点都不得注册，也不能对外可用。
 */
final class OAuthPackstubMcpOffTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        // 宿主把 Packstub 真实 MCP 关掉；CMF 自己的开关仍为真。
        $app['config']->set('packstub-agents.mcp.enabled', false);
    }

    public function test_oauth_routes_and_discovery_are_absent_when_packstub_mcp_is_off(): void
    {
        foreach ([
            'cmf-agent.oauth.token',
            'cmf-agent.oauth.revoke',
            'cmf-agent.oauth.authorize',
            'cmf-agent.oauth.authorize.submit',
            'cmf-agent.oauth.protected-resource',
            'cmf-agent.oauth.authorization-server',
        ] as $name) {
            $this->assertFalse(Route::has($name), "OAuth 路由不应存在：{$name}");
        }

        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/oauth/token')->assertNotFound();
        $this->postJson('/oauth/revoke')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->postJson('/mcp')->assertNotFound();
    }
}
