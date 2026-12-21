<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\Livewire;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthAuthCode;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthChain;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\OAuth\Support\Pkce;
use Quansitech\Cmf\Agent\Pages\AgentGuide;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\NewlyRegisteredReadTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RoleGatedReadTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * Covers the single-confirmation OAuth consent and the per-user authorization
 * management section on the authenticated Agent setup page.
 */
final class OAuthAuthorizationManagementTest extends TestCase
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
        $app['config']->set('cmf-agent.tools', [
            RegisteredTestTool::class,
            WritingTestTool::class,
            RoleGatedReadTestTool::class,
        ]);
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
        Gate::define('oauth.role.gated.read', static fn (): bool => true);
    }

    public function test_consent_shows_the_current_account_scopes_and_one_confirmation(): void
    {
        $client = $this->registerClient();
        $actor = $this->actor('Alice Example', 'alice@example.test', ['manage_agent_tokens', 'private-ability-marker']);
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($actor, 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read write offline_access'))
            ->assertOk()
            ->assertSee('Alice Example')
            ->assertSee('alice@example.test')
            // 面向用户只有一次通用确认：允许客户端以当前登录身份访问 CMF。
            ->assertSee(__(':client wants to access CMF as you. No password or token is needed here.', ['client' => $client['client_name'] ?? 'Test client']), false)
            ->assertSee(__('Allow this client to access CMF as the signed-in user?'), false)
            ->assertSee(__('Permissions are checked against your current role and tenant on every call. Revoking this client ends all of its tokens.'), false)
            ->assertSee(__('Never enter a password here — sign in on this site only.'), false)
            ->assertSee('name="decision" value="approve"', false)
            ->assertSee('name="decision" value="deny"', false)
            ->assertDontSee('name="tools[]"', false)
            ->assertDontSee('name="allow_all"', false)
            ->assertDontSee('type="checkbox"', false)
            ->assertDontSee('registered_test_tool', false)
            ->assertDontSee('writing_test_tool', false)
            ->assertDontSee('private-ability-marker', false)
            ->assertDontSee('value="'.$verifier.'"', false);
    }

    public function test_consent_account_identity_falls_back_without_guessing_other_fields(): void
    {
        $client = $this->registerClient();
        $actor = $this->actor('', 'fallback@example.test', ['manage_agent_tokens']);
        [, $challenge] = $this->pkce();
        $this->actingAs($actor, 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read'))
            ->assertOk()
            ->assertSee(__('Current account'))
            ->assertSee('fallback@example.test')
            ->assertDontSee('manage_agent_tokens');
    }

    public function test_submit_cannot_expand_the_scope_of_the_consent_request(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read'))->assertOk();

        $response = $this->post('/oauth/authorize', [
            ...$this->consentForm($consent),
            'scope' => 'read write',
        ])
            ->assertRedirect();

        $query = $this->queryParams($response);
        $this->assertSame('invalid_scope', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthChain::query()->count());
    }

    // ---------------------------------------------------------------------
    // 实时资格：不再保存授权时刻的工具快照，清单与执行都按当前角色现算
    // ---------------------------------------------------------------------

    public function test_token_carries_no_read_write_grant_and_no_tool_snapshot(): void
    {
        // 同一份请求里 read、write 都照旧可以提交（协议兼容），但令牌里既不落读写能力，
        // 也不落 tool:{name}；离线访问仍按实际签发情况落 offline_access。
        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read write');

        $this->assertSame([], $row->tools);
        $this->assertNotContains('read', $row->abilities);
        $this->assertNotContains('write', $row->abilities);
        $this->assertEmpty(
            array_filter((array) $row->abilities, static fn (string $ability): bool => str_starts_with($ability, 'tool:')),
        );
        // 协议层仍按客户端请求回显 scope，旧客户端无需改动。
        $this->assertStringContainsString('read', (string) $token->json('scope'));
        $this->assertStringContainsString('write', (string) $token->json('scope'));
    }

    public function test_a_role_denied_tool_cannot_be_listed_or_called(): void
    {
        // 角色被拒：清单里没有它、schema 取不到、执行被拒（工具本身不执行）。
        Gate::define('oauth.role.gated.read', static fn (): bool => false);
        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read');
        $access = (string) $token->json('access_token');

        $this->assertNotContains('role_gated_read_test_tool', $this->mcpToolNames($this->listMcpTools($access)->assertOk()));
        $this->getSchema($access, 'role_gated_read_test_tool')->assertOk()->assertJsonPath('result.found', false);
        $this->mcp($access, 'role_gated_read_test_tool')->assertOk()->assertJsonPath('result.isError', true);

        // 角色允许：同一令牌立刻可以列出、取 schema 并执行，不需要重新授权。
        Gate::define('oauth.role.gated.read', static fn (): bool => true);
        $this->assertContains('role_gated_read_test_tool', $this->mcpToolNames($this->listMcpTools($access)->assertOk()));
        $this->getSchema($access, 'role_gated_read_test_tool')->assertOk()->assertJsonPath('result.found', true);
        $this->mcp($access, 'role_gated_read_test_tool')->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_a_role_allowed_write_tool_is_listed_and_executable_under_a_plain_oauth_token(): void
    {
        // B1：OAuth 令牌不带 read/write、也不点名工具，写工具照样按当前角色可用。
        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read');
        $access = (string) $token->json('access_token');

        $this->assertNotContains('write', $row->abilities);
        $this->assertContains('writing_test_tool', $this->mcpToolNames($this->listMcpTools($access)->assertOk()));
        $this->getSchema($access, 'writing_test_tool')->assertOk()->assertJsonPath('result.found', true);
        $this->mcp($access, 'writing_test_tool')->assertOk()->assertJsonPath('result.isError', false);
        $this->assertSame('Updated by tool', TestUser::query()->whereKey($row->user_id)->value('name'));
    }

    public function test_role_changes_apply_immediately_without_a_new_authorization(): void
    {
        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read');
        $access = (string) $token->json('access_token');

        Gate::define('oauth.role.gated.read', static fn (): bool => false);
        $this->mcp($access)->assertOk()->assertJsonMissing(['name' => 'role_gated_read_test_tool']);

        // 角色放宽：同一次授权立刻可用，不需要重新授权。
        Gate::define('oauth.role.gated.read', static fn (): bool => true);
        $this->mcp($access)->assertOk()->assertJsonFragment(['name' => 'role_gated_read_test_tool']);
        $this->mcp($access, 'role_gated_read_test_tool')->assertOk()->assertJsonPath('result.isError', false);

        // 角色收紧：清单与执行同时失效，不需要重新登录。
        Gate::define('oauth.role.gated.read', static fn (): bool => false);
        $this->mcp($access)->assertOk()->assertJsonMissing(['name' => 'role_gated_read_test_tool']);
        $this->mcp($access, 'role_gated_read_test_tool')->assertOk()->assertJsonPath('result.isError', true);
    }

    public function test_a_role_that_later_allows_a_tool_needs_no_new_authorization(): void
    {
        Agents::useTools([RoleGatedReadTestTool::class]);
        Gate::define('oauth.role.gated.read', static fn (): bool => false);

        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read');
        $this->assertSame([], $row->tools);
        $this->mcp((string) $token->json('access_token'))->assertOk()->assertJsonMissing(['name' => 'role_gated_read_test_tool']);

        // 旧语义会把它永久锁死；现在角色允许即立即可用。
        Gate::define('oauth.role.gated.read', static fn (): bool => true);
        $this->mcp((string) $token->json('access_token'))->assertOk()->assertJsonFragment(['name' => 'role_gated_read_test_tool']);
    }

    public function test_a_tool_registered_after_consent_is_available_without_a_new_authorization(): void
    {
        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read');
        $access = (string) $token->json('access_token');

        $this->assertSame([], $row->tools);
        $this->assertNotContains('tool:newly_registered_read_test_tool', $row->abilities);
        $this->mcp($access)->assertOk()->assertJsonMissing(['name' => 'newly_registered_read_test_tool']);

        config(['cmf-agent.tools' => [
            RegisteredTestTool::class,
            WritingTestTool::class,
            RoleGatedReadTestTool::class,
            NewlyRegisteredReadTestTool::class,
        ]]);
        // 模拟下一次请求：面板启动时按新配置重新解析工具类。
        Agents::useTools(AgentPlugin::toolClasses(Filament::getPanel('admin')));

        // 新增工具不再被旧快照挡在外面，也不需要重新授权。
        $this->mcp($access)->assertOk()->assertJsonFragment(['name' => 'newly_registered_read_test_tool']);
        $this->mcp($access, 'newly_registered_read_test_tool')->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_configured_client_without_explicit_grant_types_keeps_the_default_grant_contract(): void
    {
        config(['cmf-agent.oauth.clients' => [
            'legacy-default' => [
                'name' => 'Legacy Default',
                'redirect_uris' => ['https://legacy.example.test/callback'],
                'token_endpoint_auth_method' => 'none',
            ],
        ]]);

        $client = app(\Quansitech\Cmf\Agent\OAuth\OAuthClientRegistry::class)->find('legacy-default');

        $this->assertNotNull($client);
        // 默认授权类型在原有两条之外加上设备授权码；老客户端行为不变。
        $this->assertSame(['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:device_code'], $client->grantTypes());
        $this->assertTrue($client->allowsGrant('authorization_code'));
        $this->assertTrue($client->allowsGrant('refresh_token'));
    }

    public function test_legacy_refresh_chain_without_the_offline_marker_can_still_rotate(): void
    {
        $actor = $this->actor();
        $client = $this->registerClient();
        [$chain, $row, $token] = $this->grant($actor, $client, 'read offline_access');
        OAuthToken::query()->whereKey($row->getKey())->update([
            'abilities' => json_encode(['read', 'tool:registered_test_tool', 'tool:role_gated_read_test_tool']),
        ]);

        $this->actingAs($actor, 'web');
        $rotated = $this->refresh($client, (string) $token->json('refresh_token'))->assertOk();

        $this->assertIsString($rotated->json('refresh_token'));
        $newRow = OAuthToken::query()
            ->where('chain_id', $chain->chain_id)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertContains('offline_access', $newRow->abilities);
    }

    public function test_consent_does_not_promise_offline_access_when_refresh_is_disabled(): void
    {
        config(['cmf-agent.oauth.refresh_token' => false]);
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertDontSee(__('Offline access'))
            ->assertDontSee(__('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => 1]));

        $this->get($this->authorizeUrl($client, $challenge, 'read'))
            ->assertOk()
            ->assertDontSee(__('Offline access'))
            ->assertDontSee(__('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => 1]));
    }

    public function test_consent_offline_promise_uses_the_actual_refresh_ttl(): void
    {
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 3]);
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertSee(__('Offline access'))
            ->assertSee(__('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => 3]));
    }

    public function test_consent_does_not_show_offline_access_when_it_was_not_requested(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $this->get($this->authorizeUrl($client, $challenge, 'read'))
            ->assertOk()
            ->assertDontSee(__('Offline access'))
            ->assertDontSee(__('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => 1]));
    }

    public function test_submit_cannot_add_offline_access_after_consent(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read'))->assertOk();
        $response = $this->post('/oauth/authorize', [
            ...$this->consentForm($consent),
            'scope' => 'read offline_access',
        ])
            ->assertRedirect();

        $query = $this->queryParams($response);
        $this->assertSame('invalid_scope', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthChain::query()->count());
    }

    public function test_array_scope_is_rejected_as_invalid_scope_on_get_and_post(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read'))->assertOk();

        $get = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => ['read'],
            'state' => 'state-1',
        ]))->assertRedirect();
        $getQuery = $this->queryParams($get);

        $this->assertSame('invalid_scope', $getQuery['error'] ?? null);
        $this->assertArrayNotHasKey('code', $getQuery);

        $post = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            ...$this->consentNonceField($consent),
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => ['read'],
            'state' => 'state-1',
        ])->assertRedirect();
        $postQuery = $this->queryParams($post);

        $this->assertSame('invalid_scope', $postQuery['error'] ?? null);
        $this->assertArrayNotHasKey('code', $postQuery);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertSame(0, OAuthChain::query()->count());

        $integerPost = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            ...$this->consentNonceField($consent),
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => 123,
            'state' => 'state-1',
        ])->assertRedirect();
        $integerQuery = $this->queryParams($integerPost);

        $this->assertSame('invalid_scope', $integerQuery['error'] ?? null);
        $this->assertArrayNotHasKey('code', $integerQuery);
        $this->assertSame(0, OAuthAuthCode::query()->count());
    }

    public function test_missing_scope_keeps_the_read_default_for_get_and_post(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get('/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'state-1',
        ]))->assertOk();

        $response = $this->post('/oauth/authorize', [
            'decision' => 'approve',
            ...$this->consentNonceField($consent),
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'state-1',
        ])->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayHasKey('code', $query);

        $code = OAuthAuthCode::query()
            ->where('code_hash', hash('sha256', (string) $query['code']))
            ->firstOrFail();
        $this->assertSame(['read'], $code->scopes);
    }

    public function test_refresh_rotation_preserves_the_existing_expiry_then_uses_the_current_ttl(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 2]);
        $client = $this->registerClient();
        $actor = $this->actor();
        [$chain, $firstRow, $firstToken] = $this->grant($actor, $client, 'read offline_access');
        $originalExpiry = $firstRow->refresh_expires_at?->copy();
        $this->assertNotNull($originalExpiry);

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00 UTC'));
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 5]);
        $this->actingAs($actor, 'web');
        $this->refresh($client, (string) $firstToken->json('refresh_token'))->assertOk();

        $firstRow->refresh();
        $secondRow = OAuthToken::query()->where('chain_id', $chain->chain_id)->orderByDesc('id')->firstOrFail();
        $this->assertTrue($firstRow->refresh_expires_at?->equalTo($originalExpiry));
        $this->assertTrue($secondRow->refresh_expires_at?->equalTo(now()->addDays(5)));
        $this->assertFalse($secondRow->refresh_expires_at?->equalTo($originalExpiry));
    }

    public function test_refresh_strips_legacy_internal_ability_marker_from_the_rotated_tokens(): void
    {
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 1]);
        $client = $this->registerClient();
        $actor = $this->actor();
        [, $firstRow, $firstToken] = $this->grant($actor, $client, 'read offline_access');
        $prefix = $this->confirmedRefreshPrefix();

        // 旧版本签发的行可能把内部 TTL 标记写进了 OAuthToken 与 PAT 的 abilities。
        $legacyAbilities = array_values(array_unique([...(array) $firstRow->abilities, $prefix.'1']));
        OAuthToken::query()->whereKey($firstRow->getKey())->update(['abilities' => $legacyAbilities]);
        PersonalAccessToken::query()->whereKey($firstRow->access_token_id)->update(['abilities' => $legacyAbilities]);

        $this->actingAs($actor, 'web');
        $rotated = $this->refresh($client, (string) $firstToken->json('refresh_token'))->assertOk();
        $this->assertNotNull($rotated->json('refresh_token'));

        $newPat = PersonalAccessToken::findToken((string) $rotated->json('access_token'));
        $this->assertNotNull($newPat);
        $this->assertContains('offline_access', $newPat->abilities);
        foreach ((array) $newPat->abilities as $ability) {
            $this->assertFalse(is_string($ability) && str_starts_with($ability, $prefix));
        }

        $newRow = OAuthToken::query()->where('access_token_id', $newPat->getKey())->sole();
        $this->assertContains('offline_access', $newRow->abilities);
        foreach ((array) $newRow->abilities as $ability) {
            $this->assertFalse(is_string($ability) && str_starts_with($ability, $prefix));
        }
    }

    public function test_refresh_rejects_a_legacy_confirmed_lifetime_that_drifted_and_ends_the_chain(): void
    {
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 2]);
        $client = $this->registerClient();
        $actor = $this->actor();
        [$chain, $firstRow, $firstToken] = $this->grant($actor, $client, 'read offline_access');
        $prefix = $this->confirmedRefreshPrefix();
        $legacyAbilities = array_values(array_unique([...(array) $firstRow->abilities, $prefix.'2']));
        OAuthToken::query()->whereKey($firstRow->getKey())->update(['abilities' => $legacyAbilities]);

        $refreshToken = (string) $firstToken->json('refresh_token');
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 3]);
        $this->actingAs($actor, 'web');
        $this->refresh($client, $refreshToken)
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(1, OAuthToken::query()->count());
        $this->assertSame(0, PersonalAccessToken::query()->count());
        $this->assertNotNull($chain->fresh()->revoked_at);
        $this->assertNotNull($firstRow->fresh()->revoked_at);

        config(['cmf-agent.oauth.refresh_token_ttl_days' => 2]);
        $this->refresh($client, $refreshToken)
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(1, OAuthToken::query()->count());
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_management_lists_a_legacy_null_refresh_expiry_chain_that_is_still_effective(): void
    {
        $actor = $this->actor();
        [$chain, $row] = $this->grant($actor, $this->registerClient(), 'read offline_access');
        $this->expireOnlyAccess($row);
        OAuthToken::query()->whereKey($row->getKey())->update([
            'refresh_expires_at' => null,
            'created_at' => now()->subDay(),
        ]);

        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee('client.test')
            ->assertSee($chain->created_at->format('Y-m-d H:i'));
    }

    public function test_management_hides_a_legacy_null_refresh_expiry_chain_after_the_legacy_ttl(): void
    {
        $actor = $this->actor();
        [$chain, $row] = $this->grant($actor, $this->registerClient(), 'read offline_access');
        $this->expireOnlyAccess($row);
        OAuthToken::query()->whereKey($row->getKey())->update([
            'refresh_expires_at' => null,
            'created_at' => now()->subDays(31),
        ]);

        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertDontSee('client.test')
            ->assertDontSee($chain->chain_id);
    }

    public function test_legacy_null_refresh_expiry_chain_can_rotate_and_is_upgraded_to_the_current_ttl(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        $actor = $this->actor();
        $client = $this->registerClient();
        [$chain, $row, $token] = $this->grant($actor, $client, 'read offline_access');
        OAuthToken::query()->whereKey($row->getKey())->update([
            'refresh_expires_at' => null,
            'created_at' => now()->subDays(2),
        ]);

        $this->actingAs($actor, 'web');
        $this->refresh($client, (string) $token->json('refresh_token'))->assertOk();

        $rows = OAuthToken::query()->where('chain_id', $chain->chain_id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]->refresh_expires_at);
        $this->assertTrue($rows[1]->refresh_expires_at?->equalTo(now()->addDay()));
    }

    public function test_legacy_null_refresh_expiry_does_not_bypass_an_expired_or_revoked_chain(): void
    {
        $actor = $this->actor();
        $client = $this->registerClient();
        [$chain, $row, $token] = $this->grant($actor, $client, 'read offline_access');
        OAuthToken::query()->whereKey($row->getKey())->update([
            'refresh_expires_at' => null,
            'created_at' => now()->subDays(31),
        ]);

        $this->actingAs($actor, 'web');
        $this->refresh($client, (string) $token->json('refresh_token'))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        OAuthToken::query()->whereKey($row->getKey())->update(['created_at' => now()->subDay()]);
        app(AuthorizationRevoker::class)->revokeChain($chain->chain_id);
        $this->refresh($client, (string) $token->json('refresh_token'))
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_management_lists_only_current_users_active_chains_once_without_secrets(): void
    {
        $actor = $this->actor('List Owner', 'owner@example.test');
        $other = $this->actor('Other Owner', 'other@example.test');
        $alpha = $this->registerClient('Same Client', 'https://alpha.example.test/callback');
        $beta = $this->registerClient('Same Client', 'https://beta.example.test/oauth/callback');
        $otherClient = $this->registerClient('Other Client', 'https://other.example.test/callback');

        $this->travelTo(Carbon::parse('2026-12-09 08:00:00 UTC'));
        [$olderChain, $olderRow, $olderToken] = $this->grant($actor, $alpha, 'read offline_access');

        $this->travelTo(Carbon::parse('2026-12-09 09:00:00 UTC'));
        [$newerChain, $newerRow, $newerToken] = $this->grant($actor, $beta, 'read offline_access');
        $newerRefresh = (string) $newerToken->json('refresh_token');
        $this->actingAs($actor, 'web');
        $this->refresh($beta, $newerRefresh)->assertOk();

        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        [$expiredChain, $expiredRow] = $this->grant($actor, $alpha, 'read');
        OAuthToken::query()->whereKey($expiredRow->getKey())->update([
            'expires_at' => now()->subMinute(),
        ]);

        [$revokedChain] = $this->grant($actor, $beta, 'read');
        app(AuthorizationRevoker::class)->revokeChain($revokedChain->chain_id);

        $otherChain = $this->grant($other, $otherClient, 'read')[0];
        $manual = $actor->createToken('manual', ['read'])->accessToken;

        $this->actingAs($actor, 'web');
        $response = $this->get('/admin/agent-guide')->assertOk();

        $response->assertSee(__('Authorized clients'), false)
            ->assertSee('Same Client')
            ->assertSee('beta.example.test')
            ->assertSee('alpha.example.test')
            ->assertSee($newerChain->created_at->format('Y-m-d H:i'))
            ->assertSee($olderChain->created_at->format('Y-m-d H:i'))
            ->assertSeeInOrder(['beta.example.test', 'alpha.example.test'])
            ->assertDontSee($olderChain->chain_id)
            ->assertDontSee($newerChain->chain_id)
            ->assertDontSee($expiredChain->chain_id)
            ->assertDontSee($revokedChain->chain_id)
            ->assertDontSee((string) $olderToken->json('access_token'))
            ->assertDontSee((string) $newerToken->json('access_token'))
            ->assertDontSee('other.example.test')
            ->assertDontSee((string) $otherChain->chain_id)
            ->assertDontSee('>'.$manual->getKey().'<', false);

        $this->assertSame(
            1,
            OAuthChain::query()->whereKey($newerChain->getKey())->count(),
            'Rotation must still be represented by exactly one chain row.',
        );
    }

    public function test_management_keeps_a_chain_alive_for_a_valid_refresh_token_after_access_expiry(): void
    {
        $actor = $this->actor();
        [$chain, $row] = $this->grant($actor, $this->registerClient(), 'read offline_access');
        OAuthToken::query()->whereKey($row->getKey())->update([
            'expires_at' => now()->subMinute(),
        ]);
        PersonalAccessToken::query()->whereKey($row->access_token_id)->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('Authorized clients'), false)
            ->assertSee('client.test');
    }

    public function test_management_uses_safe_client_name_fallback(): void
    {
        $actor = $this->actor();
        $client = OAuthClient::query()->create([
            'client_id' => 'blank-name-client',
            'name' => '',
            'secret_hash' => null,
            'redirect_uris' => ['https://fallback.example.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
            'is_first_party' => false,
        ]);

        $this->grant($actor, ['client_id' => 'blank-name-client', 'redirect_uris' => $client->redirect_uris]);
        $this->actingAs($actor, 'web');

        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('Unknown client'))
            ->assertSee('fallback.example.test');
    }

    public function test_management_empty_state_is_explicit(): void
    {
        $this->actingAs($this->actor(), 'web');

        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('No authorized clients'), false)
            ->assertSee(__('Clients you authorize through OAuth will appear here. You can revoke one at any time.'), false);
    }

    public function test_revoke_removes_the_chain_and_revokes_every_rotation_and_pat(): void
    {
        $actor = $this->actor();
        $client = $this->registerClient();
        [$chain, $firstRow, $firstToken] = $this->grant($actor, $client, 'read offline_access');
        $firstRefresh = (string) $firstToken->json('refresh_token');
        $this->actingAs($actor, 'web');
        $rotated = $this->refresh($client, $firstRefresh)->assertOk();
        $secondAccess = (string) $rotated->json('access_token');
        $secondRefresh = (string) $rotated->json('refresh_token');
        $rows = OAuthToken::query()->where('chain_id', $chain->chain_id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $patIds = $rows->pluck('access_token_id')->map(static fn ($id): int => (int) $id)->all();
        $manual = $actor->createToken('manual', ['read'])->accessToken;

        $management = Livewire::test(AgentGuide::class)
            ->assertTableActionExists('revoke', null, $chain)
            ->mountTableAction('revoke', $chain);

        $this->assertFalse($chain->fresh()->isRevoked());
        $management->callMountedTableAction();

        $this->assertTrue($chain->fresh()->isRevoked());
        $this->assertSame(0, OAuthToken::query()->where('chain_id', $chain->chain_id)->whereNull('revoked_at')->count());
        foreach ($patIds as $id) {
            $this->assertNull(PersonalAccessToken::query()->find($id));
        }
        $this->assertNotNull(PersonalAccessToken::query()->find($manual->getKey()));
        $this->assertSame(1, DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->count());

        $this->mcp($secondAccess)->assertUnauthorized();
        $this->refresh($client, $secondRefresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')->assertOk()->assertDontSee($chain->chain_id);

        Livewire::test(AgentGuide::class)->call('revokeAuthorization', (int) $chain->getKey());
        $this->assertSame(1, DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->count());
    }

    public function test_revoke_returns_a_clear_idempotent_outcome_and_audits_the_target_chain(): void
    {
        $actor = $this->actor();
        [$chain] = $this->grant($actor, $this->registerClient(), 'read offline_access');
        $this->actingAs($actor, 'web');
        $guide = Livewire::test(AgentGuide::class);

        $this->assertTrue($guide->instance()->revokeAuthorization((int) $chain->getKey()));
        $guide->assertNotified(__('Authorization revoked'));
        $this->assertFalse($guide->instance()->revokeAuthorization((int) $chain->getKey()));
        $guide->assertNotified(__('Authorization is already revoked'));
        $this->assertFalse($guide->instance()->revokeAuthorization(999999));
        $guide->assertNotified(__('Authorization not found'));

        $event = DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->sole();
        $meta = json_decode((string) $event->meta, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame((int) $chain->getKey(), $meta['chain_row_id'] ?? null);
        $this->assertSame($chain->chain_id, $meta['chain_id'] ?? null);
    }

    public function test_cross_user_and_forged_revocations_have_no_effect(): void
    {
        $owner = $this->actor('Owner', 'owner@example.test');
        $intruder = $this->actor('Intruder', 'intruder@example.test');
        [$chain, $row] = $this->grant($owner, $this->registerClient(), 'read offline_access');
        $pat = PersonalAccessToken::query()->findOrFail($row->access_token_id);

        $this->actingAs($intruder, 'web');
        Livewire::test(AgentGuide::class)->call('revokeAuthorization', (int) $chain->getKey());
        Livewire::test(AgentGuide::class)->call('revokeAuthorization', 999999);

        $this->assertFalse($chain->fresh()->isRevoked());
        $this->assertNotNull(PersonalAccessToken::query()->find($pat->getKey()));
        $this->assertSame(0, DB::table('cmf_agent_oauth_events')->where('type', 'revoke_ui')->count());
    }

    public function test_oauth_disabled_still_shows_and_revokes_existing_authorizations(): void
    {
        $actor = $this->actor();
        [$chain] = $this->grant($actor, $this->registerClient(), 'read offline_access');
        config(['cmf-agent.oauth.enabled' => false]);

        $this->actingAs($actor, 'web');
        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('Authorized clients'), false)
            ->assertSee('client.test');

        Livewire::test(AgentGuide::class)->call('revokeAuthorization', (int) $chain->getKey());
        $this->assertTrue($chain->fresh()->isRevoked());
    }

    public function test_missing_oauth_tables_degrade_without_breaking_the_guide(): void
    {
        $this->actingAs($this->actor(), 'web');

        foreach (['cmf_agent_oauth_events', 'cmf_agent_oauth_tokens', 'cmf_agent_oauth_codes', 'cmf_agent_oauth_clients', 'cmf_agent_oauth_chains'] as $table) {
            Schema::dropIfExists($table);
        }

        $this->get('/admin/agent-guide')
            ->assertOk()
            ->assertSee(__('Agent connection guide'), false)
            ->assertSee(__('Authorized clients are unavailable until the OAuth database tables are installed.'), false);
    }

    public function test_public_connect_page_contains_no_authorization_or_account_data(): void
    {
        $actor = $this->actor('Private Owner', 'private-owner@example.test');
        [$chain] = $this->grant($actor, $this->registerClient('Private Client', 'https://private.example.test/cb'), 'read');

        $this->get('/agent-connect')
            ->assertOk()
            ->assertDontSee(__('Authorized clients'), false)
            ->assertDontSee('Private Client')
            ->assertDontSee('private.example.test')
            ->assertDontSee('private-owner@example.test')
            ->assertDontSee($chain->chain_id);
    }

    public function test_oauth_chain_has_the_user_lookup_index(): void
    {
        $indexes = collect(Schema::getIndexes('cmf_agent_oauth_chains'));

        $this->assertTrue($indexes->contains(
            static fn (array $index): bool => $index['columns'] === ['user_type', 'user_id'],
        ));
    }

    public function test_user_lookup_index_migration_skips_an_equivalent_existing_index(): void
    {
        Schema::table('cmf_agent_oauth_chains', function (Blueprint $table): void {
            $table->dropIndex('cmf_agent_oauth_chains_user_type_user_id_index');
            $table->index(['user_type', 'user_id'], 'host_existing_user_lookup');
        });

        $migration = require __DIR__.'/../../database/migrations/2026_12_13_000001_add_user_lookup_index_to_cmf_agent_oauth_chains.php';
        $migration->up();

        $matching = collect(Schema::getIndexes('cmf_agent_oauth_chains'))
            ->filter(static fn (array $index): bool => $index['columns'] === ['user_type', 'user_id']);
        $this->assertCount(1, $matching);
        $this->assertSame('host_existing_user_lookup', $matching->first()['name']);

        $migration->down();
        $this->assertTrue(Schema::hasIndex('cmf_agent_oauth_chains', 'host_existing_user_lookup'));
    }

    public function test_default_refresh_ttl_is_one_day_and_access_ttl_stays_sixty_minutes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));

        $this->assertSame(60, (int) config('cmf-agent.oauth.access_token_ttl_minutes'));
        $this->assertSame(1, (int) config('cmf-agent.oauth.refresh_token_ttl_days'));

        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read offline_access');

        $this->assertSame(3600, (int) $token->json('expires_in'));
        $this->assertNotNull($row->refresh_expires_at);
        $this->assertTrue($row->refresh_expires_at->equalTo(now()->addDay()));
    }
    public function test_refresh_token_is_absent_without_offline_access(): void
    {
        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read');

        $this->assertNull($token->json('refresh_token'));
        $this->assertNull($row->refresh_token_hash);
        $this->assertNull($row->refresh_expires_at);
    }
    public function test_offline_access_prompt_and_refresh_issuance_are_absent_when_configuration_disables_refresh(): void
    {
        config(['cmf-agent.oauth.refresh_token' => false]);

        [$chain, $row, $token] = $this->grant($this->actor(), $this->registerClient(), 'read offline_access');

        $this->assertNull($token->json('refresh_token'));
        $this->assertSame('read', $token->json('scope'));
        $this->assertNull($row->refresh_token_hash);
        $this->assertNull($row->refresh_expires_at);
    }
    public function test_enabling_refresh_after_consent_cannot_issue_an_unpromised_refresh_token(): void
    {
        config(['cmf-agent.oauth.refresh_token' => false]);
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertDontSee(__('Offline access'));

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayHasKey('code', $query);

        $code = OAuthAuthCode::query()->where('code_hash', hash('sha256', (string) $query['code']))->firstOrFail();
        $this->assertNotContains('offline_access', $code->abilities);

        config(['cmf-agent.oauth.refresh_token' => true]);
        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();

        $this->assertNull($token->json('refresh_token'));
        $this->assertSame('read', $token->json('scope'));
        $this->assertNull(OAuthToken::query()->latest('id')->value('refresh_token_hash'));
    }
    public function test_enabling_refresh_between_consent_and_submit_requires_a_new_consent(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        config(['cmf-agent.oauth.refresh_token' => false]);
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertDontSee(__('Offline access'));

        config(['cmf-agent.oauth.refresh_token' => true]);

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);

        if (isset($query['code'])) {
            $token = $this->postJson('/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $client['client_id'],
                'code' => (string) $query['code'],
                'redirect_uri' => $client['redirect_uris'][0],
                'code_verifier' => $verifier,
            ])->assertOk();

            $this->assertNull(
                $token->json('refresh_token'),
                'Enabling refresh after the consent screen rendered must not mint an unpromised refresh token.',
            );
        }

        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertSame(0, OAuthChain::query()->count());

        config(['cmf-agent.oauth.refresh_token' => false]);
        $retry = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $retryQuery = $this->queryParams($retry);

        $this->assertSame('invalid_request', $retryQuery['error'] ?? null);
        $this->assertArrayNotHasKey('code', $retryQuery);
        $this->assertSame(0, OAuthAuthCode::query()->count());
    }
    public function test_adding_refresh_grant_between_consent_and_submit_requires_a_new_consent(): void
    {
        $client = $this->postJson('/oauth/register', [
            'client_name' => 'Authorization Code Only',
            'redirect_uris' => ['https://code-only.example.test/callback'],
            'grant_types' => ['authorization_code'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertDontSee(__('Offline access'));

        OAuthClient::query()->where('client_id', $client['client_id'])->firstOrFail()->forceFill([
            'grant_types' => ['authorization_code', 'refresh_token'],
        ])->save();

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);

        if (isset($query['code'])) {
            $token = $this->postJson('/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $client['client_id'],
                'code' => (string) $query['code'],
                'redirect_uri' => $client['redirect_uris'][0],
                'code_verifier' => $verifier,
            ])->assertOk();

            $this->assertNull(
                $token->json('refresh_token'),
                'Adding the refresh_token grant after consent rendered must not mint an unpromised refresh token.',
            );
        }

        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertSame(0, OAuthChain::query()->count());
    }
    public function test_extending_refresh_ttl_between_consent_and_submit_requires_a_new_consent(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00:00 UTC'));
        config(['cmf-agent.oauth.refresh_token_ttl_days' => 1]);
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertSee(__('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => 1]));

        config(['cmf-agent.oauth.refresh_token_ttl_days' => 3]);

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);

        if (isset($query['code'])) {
            $token = $this->postJson('/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $client['client_id'],
                'code' => (string) $query['code'],
                'redirect_uri' => $client['redirect_uris'][0],
                'code_verifier' => $verifier,
            ])->assertOk();
            $row = OAuthToken::query()->latest('id')->firstOrFail();

            $this->assertNotNull($token->json('refresh_token'));
            $this->assertTrue(
                $row->refresh_expires_at?->equalTo(now()->addDay()),
                'A submitted consent must not silently extend the refresh lifetime beyond the one-day promise it rendered.',
            );
        }

        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertSame(0, OAuthChain::query()->count());
    }
    public function test_refresh_policy_tightening_between_consent_and_submit_requires_a_new_consent(): void
    {
        config([
            'cmf-agent.oauth.refresh_token' => true,
            'cmf-agent.oauth.refresh_token_ttl_days' => 5,
        ]);
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertSee(__('This client can refresh access without asking you to sign in again for :days days, until the refresh token expires or you revoke access.', ['days' => 5]));

        config(['cmf-agent.oauth.refresh_token_ttl_days' => 1]);

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);

        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertSame(0, OAuthChain::query()->count());

        config(['cmf-agent.oauth.refresh_token_ttl_days' => 5]);

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertSee(__('Offline access'));

        config(['cmf-agent.oauth.refresh_token' => false]);

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);

        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertSame(0, OAuthChain::query()->count());
    }
    public function test_unchanged_refresh_policy_still_issues_the_promised_refresh_token(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertSee(__('Offline access'));

        $response = $this->post('/oauth/authorize', [
            ...$this->approvalPayload($client, $challenge, 'read offline_access'),
            ...$this->consentNonceField($consent),
        ])
            ->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayHasKey('code', $query);

        $code = OAuthAuthCode::query()->where('code_hash', hash('sha256', (string) $query['code']))->firstOrFail();
        $this->assertContains('offline_access', $code->abilities);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();

        $this->assertIsString($token->json('access_token'));
        $this->assertIsString($token->json('refresh_token'));
        $this->assertNotSame('', $token->json('refresh_token'));
    }
    public function test_second_get_cannot_replace_the_first_pages_refresh_consent(): void
    {
        config(['cmf-agent.oauth.refresh_token' => false]);
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $first = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()->assertDontSee(__('Offline access'));
        $firstForm = $this->consentForm($first);

        config(['cmf-agent.oauth.refresh_token' => true]);
        $second = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()->assertSee(__('Offline access'));
        $secondForm = $this->consentForm($second);

        $old = $this->post('/oauth/authorize', $firstForm)->assertRedirect();
        $query = $this->queryParams($old);
        $this->assertSame('invalid_request', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertNotSame($firstForm['consent_nonce'], $secondForm['consent_nonce']);

        $current = $this->post('/oauth/authorize', $secondForm)->assertRedirect();
        $this->assertArrayHasKey('code', $this->queryParams($current));
        $replay = $this->post('/oauth/authorize', $secondForm)->assertRedirect();
        $this->assertSame('invalid_request', $this->queryParams($replay)['error'] ?? null);
        $this->assertSame(1, OAuthAuthCode::query()->count());
    }
    public function test_consent_nonce_cannot_be_missing_forged_or_borrowed_from_another_request(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        [, $otherChallenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');
        $first = $this->consentForm($this->get($this->authorizeUrl($client, $challenge, 'read'))->assertOk());
        $other = $this->consentForm($this->get($this->authorizeUrl($client, $otherChallenge, 'read'))->assertOk());

        $missing = $first;
        unset($missing['consent_nonce']);
        $response = $this->post('/oauth/authorize', $missing)->assertRedirect();
        $this->assertSame('invalid_request', $this->queryParams($response)['error'] ?? null);

        $response = $this->post('/oauth/authorize', [...$first, 'consent_nonce' => Pkce::random(32)])->assertRedirect();
        $this->assertSame('invalid_request', $this->queryParams($response)['error'] ?? null);

        $response = $this->post('/oauth/authorize', [...$first, 'consent_nonce' => $other['consent_nonce']])->assertRedirect();
        $this->assertSame('invalid_request', $this->queryParams($response)['error'] ?? null);
        $this->assertSame(0, OAuthAuthCode::query()->count());
    }
    public function test_code_exchange_rejects_extended_refresh_ttl_and_cannot_revive_after_restore(): void
    {
        $this->assertCodeRefreshTtlChangeRejected(1, 5);
    }
    public function test_code_exchange_rejects_shortened_refresh_ttl_and_cannot_revive_after_restore(): void
    {
        $this->assertCodeRefreshTtlChangeRejected(5, 1);
    }
    public function test_authorization_code_only_client_cannot_receive_offline_access(): void
    {
        $client = $this->postJson('/oauth/register', [
            'client_name' => 'Authorization Code Only',
            'redirect_uris' => ['https://code-only.example.test/callback'],
            'grant_types' => ['authorization_code'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertDontSee(__('Offline access'));

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayHasKey('code', $query);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();

        $this->assertNull($token->json('refresh_token'));
        $this->assertSame('read', $token->json('scope'));
    }
    public function test_removing_refresh_grant_before_code_exchange_cannot_issue_or_revive_a_refresh_token(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))
            ->assertOk()
            ->assertSee(__('Offline access'));
        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayHasKey('code', $query);

        OAuthClient::query()->where('client_id', $client['client_id'])->firstOrFail()->forceFill([
            'grant_types' => ['authorization_code'],
        ])->save();

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();
        $refresh = $token->json('refresh_token');
        $row = OAuthToken::query()->latest('id')->firstOrFail();

        $this->assertIsString($token->json('access_token'));
        $this->assertNotSame('', $token->json('access_token'));
        $this->assertNull($refresh, 'The current client grant no longer permits a refresh token.');
        $this->assertNull($row->refresh_token_hash);
        $this->assertNull($row->refresh_expires_at);

        OAuthClient::query()->where('client_id', $client['client_id'])->firstOrFail()->forceFill([
            'grant_types' => ['authorization_code', 'refresh_token'],
        ])->save();

        if (is_string($refresh) && $refresh !== '') {
            $this->refresh($client, $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        }

        $this->assertSame(1, OAuthToken::query()->count());
    }
    public function test_losing_refresh_grant_revokes_an_existing_refresh_token_permanently(): void
    {
        $actor = $this->actor();
        $client = $this->registerClient();
        [$chain, $row, $grant] = $this->grant($actor, $client, 'read offline_access');
        $refresh = (string) $grant->json('refresh_token');
        $this->assertNotSame('', $refresh);

        $stored = OAuthClient::query()->where('client_id', $client['client_id'])->firstOrFail();
        $stored->forceFill(['grant_types' => ['authorization_code']])->save();

        $this->actingAs($actor, 'web');
        $this->refresh($client, $refresh)
            ->assertStatus(400)
            ->assertJsonPath('error', 'unauthorized_client');

        $stored->forceFill(['grant_types' => ['authorization_code', 'refresh_token']])->save();

        $this->refresh($client, $refresh)
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        $this->assertTrue($chain->fresh()->isRevoked());
        $this->assertNotNull($row->fresh()->revoked_at);
        $this->assertNull(PersonalAccessToken::query()->find($row->access_token_id));
        $this->assertSame(1, OAuthToken::query()->where('chain_id', $chain->chain_id)->count());
    }
    public function test_empty_grant_list_is_denied_and_restoring_explicit_grants_keeps_the_normal_flow(): void
    {
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');

        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))->assertOk();
        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayHasKey('code', $query);

        $stored = OAuthClient::query()->where('client_id', $client['client_id'])->firstOrFail();
        $stored->forceFill(['grant_types' => []])->save();

        $rejected = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertStatus(400)->assertJsonPath('error', 'unauthorized_client');

        $this->assertSame('unauthorized_client', $rejected->json('error'));
        $this->assertFalse($stored->fresh()->allowsGrant('authorization_code'));
        $this->assertFalse($stored->fresh()->allowsGrant('refresh_token'));
        $this->assertSame(0, OAuthToken::query()->count());

        $stored->forceFill(['grant_types' => ['authorization_code', 'refresh_token']])->save();

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();

        $this->assertIsString($token->json('access_token'));
        $this->assertIsString($token->json('refresh_token'));
    }

    /** @return array{0: OAuthChain, 1: OAuthToken, 2: TestResponse} */
    private function grant(TestUser $actor, array $client, string $scope = 'read'): array
    {
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($actor, 'web');
        $consent = $this->get($this->authorizeUrl($client, $challenge, $scope))->assertOk();

        $response = $this->post('/oauth/authorize', $this->consentForm($consent))
            ->assertRedirect();
        $query = $this->queryParams($response);
        $this->assertArrayNotHasKey('error', $query);
        $this->assertArrayHasKey('code', $query);

        $token = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => (string) $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ])->assertOk();

        $row = OAuthToken::query()
            ->where('user_id', $actor->getKey())
            ->where('user_type', $actor->getMorphClass())
            ->latest('id')
            ->firstOrFail();
        $chain = OAuthChain::query()->where('chain_id', $row->chain_id)->firstOrFail();

        return [$chain, $row, $token];
    }

    /** @return array<string, mixed> */
    private function registerClient(string $name = 'Test Client', string $redirect = 'https://client.test/callback'): array
    {
        return $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => [$redirect],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();
    }

    private function assertCodeRefreshTtlChangeRejected(int $confirmedDays, int $currentDays): void
    {
        config(['cmf-agent.oauth.refresh_token_ttl_days' => $confirmedDays]);
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $this->actingAs($this->actor(), 'web');
        $consent = $this->get($this->authorizeUrl($client, $challenge, 'read offline_access'))->assertOk();
        $approved = $this->post('/oauth/authorize', $this->consentForm($consent))->assertRedirect();
        $query = $this->queryParams($approved);
        $this->assertArrayHasKey('code', $query);
        $payload = [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'code' => $query['code'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_verifier' => $verifier,
        ];

        config(['cmf-agent.oauth.refresh_token_ttl_days' => $currentDays]);
        $this->postJson('/oauth/token', $payload)
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant')
            ->assertJsonPath('error_description', 'The confirmed refresh lifetime changed before the code was exchanged.');
        $this->assertSame(0, OAuthToken::query()->count());
        $this->assertSame(0, PersonalAccessToken::query()->count());

        config(['cmf-agent.oauth.refresh_token_ttl_days' => $confirmedDays]);
        $this->postJson('/oauth/token', $payload)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, OAuthToken::query()->count());
        $this->assertNotNull(OAuthChain::query()->sole()->revoked_at);
    }

    /** @return array{0: string, 1: string} */
    private function pkce(): array
    {
        $verifier = Pkce::random(50);

        return [$verifier, Pkce::challenge($verifier)];
    }

    private function confirmedRefreshPrefix(): string
    {
        $prefix = (new \ReflectionClass(OAuthIssuer::class))->getConstant('CONFIRMED_REFRESH_PREFIX');
        $this->assertIsString($prefix);

        return $prefix;
    }

    private function authorizeUrl(array $client, string $challenge, string $scope, ?string $state = 'state-1'): string
    {
        return '/oauth/authorize?'.http_build_query(array_filter([
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'state' => $state,
        ], static fn ($value): bool => $value !== null));
    }

    /** @return array<string, mixed> */
    private function approvalPayload(array $client, string $challenge, string $scope): array
    {
        return [
            'decision' => 'approve',
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uris'][0],
            'response_type' => 'code',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $scope,
            'state' => 'state-1',
        ];
    }

    /** @return array<string, string> */
    private function queryParams(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }

    /** @param list<string> $abilities */
    private function actor(string $name = 'Test Actor', string $email = 'actor@example.test', array $abilities = ['manage_agent_tokens']): TestUser
    {
        return TestUser::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => 'test-only',
            'abilities' => $abilities,
        ]);
    }

    private function refresh(array $client, string $refreshToken): TestResponse
    {
        return $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $refreshToken,
        ]);
    }

    private function expireOnlyAccess(OAuthToken $row): void
    {
        OAuthToken::query()->whereKey($row->getKey())->update(['expires_at' => now()->subMinute()]);
        PersonalAccessToken::query()->whereKey($row->access_token_id)->update(['expires_at' => now()->subMinute()]);
    }

    /** 业务清单与调用都走四个固定入口；答案整理回原来的 tools/list / tools/call 形状。 */
    private function mcp(string $token, ?string $tool = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $tool === null ? $this->listMcpTools($token) : $this->callMcpTool($token, $tool, []);
    }
}
