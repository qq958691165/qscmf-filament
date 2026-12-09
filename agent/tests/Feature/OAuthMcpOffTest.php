<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * OAuth routes are only registered when BOTH cmf-agent.oauth.enabled and
 * cmf-agent.enable_packstub_mcp are on. With the MCP endpoint off, turning OAuth
 * on must still register nothing.
 */
final class OAuthMcpOffTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('cmf-agent.enable_packstub_mcp', false);
    }

    public function test_oauth_routes_are_absent_when_the_mcp_endpoint_is_off(): void
    {
        $this->assertFalse(Route::has('cmf-agent.oauth.token'));

        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/oauth/token')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
    }
}
