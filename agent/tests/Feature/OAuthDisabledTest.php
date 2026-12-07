<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * With the default config (cmf-agent.oauth.enabled = false) the whole
 * authorization server is absent: none of its routes are registered and
 * every endpoint answers 404.
 */
final class OAuthDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Explicitly the defaults an app ships with.
        $app['config']->set('cmf-agent.oauth.enabled', false);
    }

    public function test_oauth_routes_are_not_registered_when_disabled(): void
    {
        foreach ([
            'cmf-agent.oauth.authorize',
            'cmf-agent.oauth.authorize.submit',
            'cmf-agent.oauth.token',
            'cmf-agent.oauth.revoke',
            'cmf-agent.oauth.register',
            'cmf-agent.oauth.authorization-server',
            'cmf-agent.oauth.protected-resource',
        ] as $name) {
            $this->assertFalse(Route::has($name), "Route [{$name}] should not exist when OAuth is disabled.");
        }

        $this->get('/oauth/authorize')->assertNotFound();
        $this->postJson('/oauth/token')->assertNotFound();
        $this->postJson('/oauth/register')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource')->assertNotFound();
    }
}
