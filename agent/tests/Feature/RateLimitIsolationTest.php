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
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * /mcp, /oauth/register and /oauth/authorize are all reachable without a
 * session. Laravel's plain `throttle:max,minutes` hashes guests by IP only, so
 * these routes used to share one cache key: normal MCP traffic could exhaust
 * the registration limit (and its 60-minute window), blocking the official
 * script from registering again. These tests go through the real route
 * middleware chain with one IP and one cache store.
 */
final class RateLimitIsolationTest extends TestCase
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
        $app['config']->set('cmf-agent.tools', [RegisteredTestTool::class]);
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

        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    /**
     * The stock MCP throttle lives in the vendor middleware config. Assert the
     * real route carries our named limiter (and no plain throttle:60,1), so the
     * isolation cannot silently fall back to the shared key space.
     */
    public function test_anonymous_routes_use_dedicated_named_throttles(): void
    {
        $routes = app('router')->getRoutes()->getRoutes();

        $mcp = null;
        foreach ($routes as $route) {
            if ($route->uri() === 'mcp' && in_array('POST', $route->methods(), true)) {
                $mcp = $route;
                break;
            }
        }

        $this->assertNotNull($mcp);
        $mcpMiddleware = $mcp->gatherMiddleware();
        $this->assertContains('throttle:cmf-agent-mcp', $mcpMiddleware);
        $this->assertNotContains('throttle:60,1', $mcpMiddleware);

        $register = app('router')->getRoutes()->getByName('cmf-agent.oauth.register');
        $this->assertContains('throttle:cmf-agent-oauth-register', $register->gatherMiddleware());

        $authorize = app('router')->getRoutes()->getByName('cmf-agent.oauth.authorize');
        $this->assertContains('throttle:cmf-agent-oauth-authorize', $authorize->gatherMiddleware());

        // All three named limiters are registered on the real RateLimiter.
        foreach (['cmf-agent-mcp', 'cmf-agent-oauth-register', 'cmf-agent-oauth-authorize'] as $name) {
            $this->assertNotNull(app('Illuminate\Cache\RateLimiter')->limiter($name), $name);
        }
    }

    public function test_mcp_traffic_does_not_exhaust_the_registration_limit(): void
    {
        // One registration is enough to hit the shared bucket under the old key.
        $this->registerDeviceClient()->assertStatus(201);

        for ($i = 0; $i < 12; $i++) {
            $this->mcpRpc(null, 'tools/list')->assertOk();
        }

        $this->registerDeviceClient()->assertStatus(201);
    }

    public function test_exhausted_registration_limit_does_not_block_mcp_or_authorize(): void
    {
        $client = null;

        for ($i = 0; $i < 10; $i++) {
            $response = $this->registerAuthorizeClient()->assertStatus(201);
            $client ??= $response->json();
        }

        $this->registerAuthorizeClient()->assertStatus(429);

        // MCP keeps its own 60/min bucket: 55 calls stay below it, while a
        // shared 10-hit registration bucket would cut this off after 50.
        for ($i = 0; $i < 55; $i++) {
            $this->mcpRpc(null, 'tools/list')->assertOk();
        }

        $this->actingAs($this->actor(), 'web');
        $this->get('/oauth/authorize?'.$this->authorizeQuery($client))->assertOk();
    }

    public function test_exhausted_mcp_limit_does_not_block_authorize_or_registration(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->mcpRpc(null, 'tools/list')->assertOk();
        }

        $this->mcpRpc(null, 'tools/list')->assertStatus(429);

        $client = $this->registerAuthorizeClient()->assertStatus(201)->json();

        $this->actingAs($this->actor(), 'web');
        $this->get('/oauth/authorize?'.$this->authorizeQuery($client))->assertOk();
    }

    public function test_exhausted_authorize_limit_does_not_block_mcp_or_registration(): void
    {
        $client = $this->registerAuthorizeClient()->assertStatus(201)->json();

        $this->actingAs($this->actor(), 'web');
        $query = $this->authorizeQuery($client);

        for ($i = 0; $i < 30; $i++) {
            $this->get('/oauth/authorize?'.$query)->assertOk();
        }

        $this->get('/oauth/authorize?'.$query)->assertStatus(429);

        // MCP and registration have their own counters.
        for ($i = 0; $i < 35; $i++) {
            $this->mcpRpc(null, 'tools/list')->assertOk();
        }

        $this->registerDeviceClient()->assertStatus(201);
    }

    public function test_after_mcp_traffic_and_revocation_a_client_can_register_and_restart_device_authorization(): void
    {
        $client = $this->registerDeviceClient()->assertStatus(201)->json();
        $device = $this->startDevice($client);
        $actor = $this->actor();

        $this->actingAs($actor, 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        $token = $this->poll($client, $device['device_code'])->assertOk();
        $access = (string) $token->json('access_token');
        $refresh = (string) $token->json('refresh_token');

        for ($i = 0; $i < 12; $i++) {
            $this->listMcpTools($access)->assertOk();
        }

        $this->postJson('/oauth/revoke', [
            'client_id' => $client['client_id'],
            'token' => $refresh,
        ])->assertOk();

        // The revoked chain can no longer refresh.
        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $refresh,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // Re-registration and a fresh device authorization must not hit 429.
        $again = $this->registerDeviceClient()->assertStatus(201)->json();
        $device2 = $this->startDevice($again);

        $this->actingAs($actor, 'web')
            ->post('/oauth/device', ['user_code' => $device2['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        $this->poll($again, $device2['device_code'])
            ->assertOk()
            ->assertJsonStructure(['access_token', 'refresh_token']);
    }

    private function registerDeviceClient(): TestResponse
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Device Client '.uniqid(),
            'grant_types' => [self::DEVICE_GRANT, 'refresh_token'],
            'response_types' => [],
            'token_endpoint_auth_method' => 'none',
        ]);
    }

    private function registerAuthorizeClient(): TestResponse
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Authorize Client '.uniqid(),
            'redirect_uris' => ['https://client.test/callback'],
            'token_endpoint_auth_method' => 'none',
        ]);
    }

    /** @param  array<string, mixed>  $client */
    private function authorizeQuery(array $client): string
    {
        $verifier = Pkce::random(50);

        return http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => Pkce::challenge($verifier),
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'state-1',
        ]);
    }

    /** @param  array<string, mixed>  $client */
    private function startDevice(array $client): array
    {
        return $this->postJson('/oauth/device/code', [
            'client_id' => $client['client_id'],
            'scope' => 'read write offline_access',
        ])->assertOk()->json();
    }

    /** @param  array<string, mixed>  $client */
    private function poll(array $client, string $deviceCode): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => self::DEVICE_GRANT,
            'client_id' => $client['client_id'],
            'device_code' => $deviceCode,
        ]);
    }

    private function actor(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Rate limit actor',
            'email' => 'rate-limit-'.uniqid().'@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
    }
}
