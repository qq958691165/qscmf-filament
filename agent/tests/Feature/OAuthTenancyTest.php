<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\Tenant;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TenantMemberUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\TenantPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Review finding #1: on a tenancy panel the authorization endpoint runs at the
 * root (no tenant in the URL), so it must resolve and validate the workspace
 * from the client registration before it can mint a scoped token. Covered as a
 * real HTTP flow in three states: member, non-member and missing workspace.
 */
final class OAuthTenancyTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        $providers = array_values(array_filter(
            parent::getPackageProviders($app),
            static fn (string $provider): bool => $provider !== AdminPanelProvider::class,
        ));

        $providers[] = TenantPanelProvider::class;
        $providers[] = SanctumServiceProvider::class;

        return $providers;
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TenantMemberUser::class);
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

    public function test_member_of_the_bound_workspace_gets_a_tenant_scoped_token(): void
    {
        Tenant::query()->create(['name' => 'Acme', 'slug' => 'acme']);
        $this->actingAs($this->member(['acme']), 'web');

        $client = $this->registerClient(['tenant_slug' => 'acme']);
        [$verifier, $challenge] = $this->pkce();
        $code = $this->approve($client, $challenge);

        $this->exchange($client, $code, $verifier)->assertOk()->assertJsonStructure(['access_token']);

        $token = OAuthToken::query()->latest('id')->firstOrFail();
        $this->assertContains('tenant:acme', (array) $token->abilities);
    }

    public function test_client_without_a_workspace_on_a_tenancy_panel_is_refused_on_consent(): void
    {
        Tenant::query()->create(['name' => 'Acme', 'slug' => 'acme']);
        $this->actingAs($this->member(['acme']), 'web');

        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $response = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ]))->assertRedirect();

        $this->assertSame('access_denied', $this->queryParams($response)['error'] ?? null);
    }

    public function test_client_without_a_workspace_is_refused_on_submit(): void
    {
        Tenant::query()->create(['name' => 'Acme', 'slug' => 'acme']);
        $this->actingAs($this->member(['acme']), 'web');

        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $response = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ])->assertRedirect();

        $query = $this->queryParams($response);
        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
    }

    public function test_user_without_membership_is_refused(): void
    {
        Tenant::query()->create(['name' => 'Acme', 'slug' => 'acme']);
        $this->actingAs($this->member([]), 'web');

        $client = $this->registerClient(['tenant_slug' => 'acme']);
        [, $challenge] = $this->pkce();

        $response = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ]))->assertRedirect();

        $this->assertSame('access_denied', $this->queryParams($response)['error'] ?? null);
    }

    /** @param  array<int, string>  $tenantSlugs */
    private function member(array $tenantSlugs): TenantMemberUser
    {
        return TenantMemberUser::query()->create([
            'name' => 'Tenant actor',
            'email' => 'tenant-actor@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
            'tenant_slugs' => $tenantSlugs,
        ]);
    }

    /** @return array<string, mixed> */
    private function registerClient(array $overrides = []): array
    {
        $payload = array_merge([
            'client_name' => 'Tenant Client',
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
        $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ]))->assertOk();

        $response = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 'read',
            'state' => 'st',
        ])->assertRedirect();

        $query = $this->queryParams($response);
        $this->assertArrayNotHasKey('error', $query);
        $this->assertArrayHasKey('code', $query);

        return (string) $query['code'];
    }

    /** @param  array<string, mixed>  $client */
    private function exchange(array $client, string $code, string $verifier): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $code,
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ]);
    }

    /** @return array<string, mixed> */
    private function queryParams(TestResponse $response): array
    {
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }
}
