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
 * The ways the authorization server must refuse to leak a code or a token:
 * a redirect_uri it cannot trust, code replay, a wrong PKCE verifier, a
 * mismatched redirect on exchange, an unknown scope, a missing client secret
 * and the registration rate limit. Everything goes through the real HTTP
 * routes — no internal method is called in place of a request.
 */
final class OAuthSecurityTest extends TestCase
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

    public function test_unknown_client_and_unregistered_redirect_are_refused_locally(): void
    {
        $this->actingAs($this->actor(), 'web');

        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => 'does-not-exist',
            'redirect_uri' => 'https://evil.test/callback',
            'code_challenge' => Pkce::challenge(Pkce::random(50)),
            'code_challenge_method' => 'S256',
        ]))->assertStatus(400)->assertSee('invalid_client');

        $client = $this->registerClient();

        // A redirect_uri the client did not register must not be redirected to.
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => 'https://evil.test/callback',
            'code_challenge' => Pkce::challenge(Pkce::random(50)),
            'code_challenge_method' => 'S256',
            'scope' => 'read',
        ]))->assertStatus(400)->assertSee('invalid_request');
    }

    public function test_authorization_code_replay_revokes_the_issued_pat(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');
        $code = $this->approve($client, $challenge);

        $first = $this->token($client, $code, $verifier)->assertOk();
        $access = (string) $first->json('access_token');
        $this->mcp($access)->assertOk();

        // Replaying a consumed code fails and revokes the PAT the code already minted.
        $this->token($client, $code, $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->mcp($access)->assertUnauthorized();
    }

    public function test_wrong_code_verifier_is_rejected(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge);

        $this->token($client, $code, Pkce::random(50))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_redirect_uri_mismatch_on_exchange_is_rejected(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $code = $this->approve($client, $challenge);

        $this->token($client, $code, $verifier, 'https://client.test/other')
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_invalid_scope_redirects_with_error(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');

        $response = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => Pkce::challenge(Pkce::random(50)),
            'code_challenge_method' => 'S256',
            'scope' => 'admin',
            'state' => 'st',
        ]))->assertRedirect();

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame('invalid_scope', $query['error'] ?? null);
        $this->assertSame('st', $query['state'] ?? null);
    }

    public function test_state_is_optional(): void
    {
        $client = $this->registerClient();
        $this->actingAs($this->actor(), 'web');

        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => Pkce::challenge(Pkce::random(50)),
            'code_challenge_method' => 'S256',
            'scope' => 'read',
        ]))->assertOk();
    }

    public function test_confidential_client_must_present_the_correct_secret(): void
    {
        $client = $this->registerClient(['token_endpoint_auth_method' => 'client_secret_basic']);
        $this->assertNotEmpty($client['client_secret'] ?? null);

        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');
        $code = $this->approve($client, $challenge);

        // Wrong secret: refused, and the code is not consumed.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ], [
            'Authorization' => 'Basic '.base64_encode($client['client_id'].':wrong-secret'),
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        // Correct secret: accepted.
        $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ], [
            'Authorization' => 'Basic '.base64_encode($client['client_id'].':'.$client['client_secret']),
        ])->assertOk()->assertJsonStructure(['access_token']);
    }

    public function test_registration_endpoint_is_rate_limited(): void
    {
        $status = 0;

        for ($i = 1; $i <= 11; $i++) {
            $status = $this->postJson('/oauth/register', [
                'client_name' => 'Client '.$i,
                'redirect_uris' => ['https://client.test/callback'],
                'token_endpoint_auth_method' => 'none',
            ])->getStatusCode();
        }

        $this->assertSame(429, $status);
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
    private function approve(array $client, string $challenge): string
    {
        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
        ]))->assertOk();

        $response = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            ...$this->consentNonceField($consent),
        ])->assertRedirect();

        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);

        return (string) $query['code'];
    }

    /** @param  array<string, mixed>  $client */
    private function token(array $client, string $code, string $verifier, ?string $redirectUri = null): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'redirect_uri' => $redirectUri ?? $client['redirect_uris'][0],
            'code_verifier' => $verifier,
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

    private function mcp(?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $headers = ['Accept' => 'application/json, text/event-stream'];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => [],
        ], $headers);
    }
}
