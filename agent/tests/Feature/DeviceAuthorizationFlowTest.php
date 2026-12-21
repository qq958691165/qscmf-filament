<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthClient;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthDeviceCode;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\OAuthException;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * RFC 8628-style device authorization over the real HTTP routes: the official
 * script asks for a code, the person confirms in a browser, the script polls the
 * token endpoint, and the token behaves like any other CMF agent token.
 */
final class DeviceAuthorizationFlowTest extends TestCase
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
        $app['config']->set('cmf-agent.tools', [RegisteredTestTool::class, WritingTestTool::class]);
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

    public function test_device_flow_issues_a_working_token_after_the_person_approves(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);

        $this->assertNotSame('', $device['user_code']);
        $this->assertSame(1, $device['interval']);
        $this->assertStringContainsString('/oauth/device', (string) $device['verification_uri']);
        $this->assertStringContainsString('user_code='.rawurlencode($device['user_code']), (string) $device['verification_uri_complete']);

        // Nothing approved yet: the script keeps polling.
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');

        // The browser page shows the code and the client, and nothing secret.
        $page = $this->actingAs($this->actor(), 'web')
            ->get('/oauth/device?user_code='.rawurlencode($device['user_code']))
            ->assertOk()
            ->assertSee($device['user_code'])
            ->assertSee('Device Client')
            ->assertSee(__('Approve'), false)
            ->assertSee(__('Deny'), false)
            ->assertDontSee('name="scope"', false)
            ->assertDontSee('name="code_challenge"', false);

        $this->assertStringNotContainsString($device['device_code'], $page->getContent());

        $this->post('/oauth/device', [
            'user_code' => $device['user_code'],
            'decision' => 'approve',
        ])->assertRedirect();

        $token = $this->poll($client, $device['device_code'])
            ->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonStructure(['access_token', 'refresh_token', 'expires_in', 'scope']);

        $access = (string) $token->json('access_token');
        $refresh = (string) $token->json('refresh_token');
        $initialPat = PersonalAccessToken::findToken($access);
        $this->assertNotNull($initialPat);
        $this->assertNotContains('confirmed_refresh:1', $initialPat->abilities);
        $initialOAuth = OAuthToken::query()->where('access_token_id', $initialPat->getKey())->sole();
        $this->assertNotContains('confirmed_refresh:1', $initialOAuth->abilities);
        $this->assertStringContainsString('read', (string) $token->json('scope'));

        // The token is an ordinary CMF agent token: realtime tool list, calls work.
        $tools = $this->listMcpTools($access)->assertOk();
        $this->assertContains('registered_test_tool', $this->mcpToolNames($tools));
        $this->callMcpTool($access, 'registered_test_tool', [])
            ->assertOk()
            ->assertJsonPath('result.isError', false);

        // A device code is single use.
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');

        // Refresh rotation works and kills the previous access token.
        $rotated = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $refresh,
        ])->assertOk();

        $access2 = (string) $rotated->json('access_token');
        $this->assertNotSame($access, $access2);
        $rotatedPat = PersonalAccessToken::findToken($access2);
        $this->assertNotNull($rotatedPat);
        $this->assertNotContains('confirmed_refresh:1', $rotatedPat->abilities);
        $rotatedOAuth = OAuthToken::query()->where('access_token_id', $rotatedPat->getKey())->sole();
        $this->assertNotContains('confirmed_refresh:1', $rotatedOAuth->abilities);
        $this->listMcpTools($access)->assertUnauthorized();
        $this->listMcpTools($access2)->assertOk();

        // Revoking the client ends the chain.
        $this->postJson('/oauth/revoke', ['token' => $access2, 'client_id' => $client['client_id']])
            ->assertOk()
            ->assertContent('');
        $this->listMcpTools($access2)->assertUnauthorized();
    }

    public function test_denying_the_device_request_ends_the_poll_with_access_denied(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);

        $this->actingAs($this->actor(), 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'deny'])
            ->assertRedirect();

        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'access_denied');

        $this->get('/oauth/device?user_code='.rawurlencode($device['user_code']))
            ->assertOk()
            ->assertSee(__('This request was denied. You can close this page.'), false);
    }

    public function test_an_expired_device_code_cannot_be_approved_or_exchanged(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);

        OAuthDeviceCode::query()->update(['expires_at' => now()->subMinute()]);

        $this->get('/oauth/device?user_code='.rawurlencode($device['user_code']))
            ->assertOk()
            ->assertSee(__('This confirmation code expired. Ask the script to start again.'), false);

        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'expired_token');
    }

    public function test_an_unknown_confirmation_code_is_reported_without_leaking_anything(): void
    {
        $this->get('/oauth/device?user_code=ZZZZ-ZZZZ')
            ->assertOk()
            ->assertSee(__('This confirmation code was not found. Ask the script to start again.'), false)
            ->assertDontSee('name="decision"', false);
    }

    public function test_device_tokens_follow_live_role_changes(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);
        $actor = $this->actor();

        $this->actingAs($actor, 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        $access = (string) $this->poll($client, $device['device_code'])->assertOk()->json('access_token');
        $this->listMcpTools($access)->assertOk();

        // Losing the permission is a 403, not a 401: no new authorization helps.
        $actor->forceFill(['abilities' => []])->save();

        $this->listMcpTools($access)
            ->assertForbidden()
            ->assertJsonPath('error', 'insufficient_permissions');

        $this->mcpRpc(null, 'tools/call', ['name' => 'cmf_list_tools', 'arguments' => (object) []])
            ->assertUnauthorized()
            ->assertJsonPath('error', 'invalid_token');
    }

    public function test_the_device_endpoint_rejects_a_client_without_the_device_grant(): void
    {
        $client = $this->postJson('/oauth/register', [
            'client_name' => 'Code Only Client',
            'redirect_uris' => ['https://client.test/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();

        $this->postJson('/oauth/device/code', ['client_id' => $client['client_id']])
            ->assertStatus(400)
            ->assertJsonPath('error', 'unauthorized_client');
    }

    public function test_a_device_client_registers_without_any_redirect_uri(): void
    {
        $client = $this->deviceOnlyClient();

        $this->assertSame([], $client['redirect_uris']);
        $this->assertSame([self::DEVICE_GRANT, 'refresh_token'], $client['grant_types']);
        $this->assertSame([], $client['response_types']);
        $this->assertSame('none', $client['token_endpoint_auth_method']);
    }

    public function test_the_confirmation_form_carries_a_csrf_token_and_the_submit_route_is_protected(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);

        // 表单必须带 @csrf，且不出现任何密码/令牌输入框。
        $this->actingAs($this->actor(), 'web')
            ->get('/oauth/device?user_code='.rawurlencode($device['user_code']))
            ->assertOk()
            ->assertSee('name="_token"', false)
            ->assertSee('name="decision"', false)
            ->assertDontSee('name="password"', false)
            ->assertDontSee('name="access_token"', false);

        // 审批 POST 挂在 web 组上，CSRF 校验由该组的 ValidateCsrfToken 提供。
        // 测试环境 Laravel 会跳过校验，所以这里断言路由结构，而不是伪造一次 419。
        $route = app('router')->getRoutes()->getByName('cmf-agent.oauth.device.submit');
        $this->assertNotNull($route);
        $this->assertContains('web', $route->middleware());
        $this->assertContains(PreventRequestForgery::class, app('router')->getMiddlewareGroups()['web']);

        // 未审批的设备码仍然在等确认。
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');
    }

    public function test_approval_is_refused_when_the_token_page_is_disabled(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);
        config(['cmf-agent.enable_packstub_mcp' => false]);

        $this->actingAs($this->actor(), 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertNotFound();

        config(['cmf-agent.enable_packstub_mcp' => true]);
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');
    }

    public function test_approval_is_refused_for_a_person_without_manage_agent_token(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);
        $actor = $this->actor();
        $actor->forceFill(['abilities' => []])->save();

        $this->actingAs($actor, 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertForbidden();

        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');
    }

    public function test_a_device_code_approved_by_one_person_cannot_be_reapproved_by_another(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);
        $first = $this->actor();

        $this->actingAs($first, 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        // 同一个人重复审批是幂等的（刷新页面不会改变结果）。
        $this->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        // 换一个人审批必须被拒：否则第二个人的身份会覆盖第一个人的授权主体。
        $second = $this->actor('Second Actor', 'second@example.test');
        $this->actingAs($second, 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect()
            ->assertSessionHasErrors('user_code');

        $access = (string) $this->poll($client, $device['device_code'])->assertOk()->json('access_token');
        $this->assertSame((string) $first->getKey(), (string) PersonalAccessToken::findToken($access)?->tokenable_id);
    }

    public function test_a_denied_or_consumed_device_code_cannot_be_approved(): void
    {
        $client = $this->deviceOnlyClient();

        $denied = $this->startDevice($client);
        $this->actingAs($this->actor(), 'web')
            ->post('/oauth/device', ['user_code' => $denied['user_code'], 'decision' => 'deny'])
            ->assertRedirect();
        $this->post('/oauth/device', ['user_code' => $denied['user_code'], 'decision' => 'approve'])
            ->assertRedirect()
            ->assertSessionHasErrors('user_code');

        $used = $this->startDevice($client);
        $this->post('/oauth/device', ['user_code' => $used['user_code'], 'decision' => 'approve'])
            ->assertRedirect();
        $this->poll($client, $used['device_code'])->assertOk();
        $this->post('/oauth/device', ['user_code' => $used['user_code'], 'decision' => 'approve'])
            ->assertRedirect()
            ->assertSessionHasErrors('user_code');
    }

    public function test_device_exchange_rejects_a_changed_confirmed_refresh_lifetime(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);
        $this->actingAs($this->actor(), 'web')
            ->post('/oauth/device', ['user_code' => $device['user_code'], 'decision' => 'approve'])
            ->assertRedirect();

        config(['cmf-agent.oauth.refresh_token_ttl_days' => 2]);
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
        $row = OAuthDeviceCode::query()->sole();
        $this->assertNotNull($row->consumed_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        config(['cmf-agent.oauth.refresh_token_ttl_days' => 1]);
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
    }

    public function test_another_client_cannot_poll_or_change_a_device_code(): void
    {
        $owner = $this->deviceOnlyClient();
        $attacker = $this->deviceOnlyClient();
        $device = $this->startDevice($owner);
        $row = OAuthDeviceCode::query()->sole();
        $before = $row->last_polled_at;

        $this->poll($attacker, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_grant');
        $this->assertSame($before?->toJSON(), $row->fresh()->last_polled_at?->toJSON());
        $this->poll($owner, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');
        $this->assertNotNull($row->fresh()->last_polled_at);
    }

    public function test_polling_faster_than_the_interval_returns_slow_down_and_records_the_poll(): void
    {
        $client = $this->deviceOnlyClient();
        $device = $this->startDevice($client);

        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');
        $this->assertNotNull(OAuthDeviceCode::query()->sole()->last_polled_at, '轮询时间必须落库才能限速');

        // 间隔未到：按 RFC 8628 回 slow_down，并给出放宽后的间隔。
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'slow_down')
            ->assertJsonPath('interval', 6);

        $this->travel(2)->seconds();
        $this->poll($client, $device['device_code'])
            ->assertStatus(400)
            ->assertJsonPath('error', 'authorization_pending');
    }

    public function test_device_codes_are_unique_and_stored_only_as_hashes(): void
    {
        $client = $this->deviceOnlyClient();
        $codes = [];
        for ($i = 0; $i < 15; $i++) {
            $codes[] = $this->startDevice($client)['user_code'];
        }

        $this->assertCount(15, array_unique($codes));
        $stored = OAuthDeviceCode::query()->pluck('user_code_hash')->all();
        $this->assertCount(15, array_unique($stored));
        foreach ($codes as $code) {
            $this->assertNotContains($code, $stored, '确认码只能以哈希形式保存');
        }
    }

    public function test_a_device_code_bound_to_a_workspace_needs_an_accessible_tenant(): void
    {
        $issuer = app(OAuthIssuer::class);
        $client = OAuthClient::query()->create([
            'client_id' => 'device-tenant-client',
            'name' => 'Device Tenant Client',
            'redirect_uris' => [],
            'grant_types' => [self::DEVICE_GRANT],
            'token_endpoint_auth_method' => 'none',
        ]);
        $device = $this->issuerStart($issuer, $client);
        $row = OAuthDeviceCode::query()->sole();
        $tenant = new TenantModel(['id' => 7]);

        // 客户端未绑定工作区：拒绝（与 AuthorizeController::establishTenantContext 同一条判定）。
        $this->assertDeviceTenantDenied($issuer, $row, $this->tenantUser(true), static fn (): ?Model => $tenant, 'This client is not bound to a workspace.');

        $row->tenant_slug = 'acme';
        $row->save();

        $this->assertDeviceTenantDenied($issuer, $row, $this->tenantUser(true), static fn (): ?Model => null, 'The workspace for this authorization could not be determined.');
        $this->assertDeviceTenantDenied($issuer, $row, $this->tenantUser(false), static fn (): ?Model => $tenant, 'You may not access that workspace.');

        // 本人可访问时通过；审批之后失去成员关系，兑换时同样拒绝，令牌不落地。
        $member = $this->tenantUser(true);
        $issuer->assertDeviceTenantAccess($row, $member, static fn (): ?Model => $tenant);
        $issuer->approveDeviceCode($row, $member);

        try {
            $issuer->exchangeDeviceCode($client, $device['device_code'], ['read'], static fn (): ?Model => null);
            $this->fail('兑换时失去工作区访问权必须拒绝');
        } catch (OAuthException $exception) {
            $this->assertSame('access_denied', $exception->error);
        }

        $this->assertNull(OAuthDeviceCode::query()->sole()->consumed_at, '被拒的兑换不得消耗设备码');
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    private function issuerStart(OAuthIssuer $issuer, OAuthClient $client): array
    {
        $started = $issuer->startDeviceAuthorization($client, ['read', 'offline_access'], 'acme');
        $row = OAuthDeviceCode::query()->sole();
        $row->tenant_slug = null;
        $row->save();

        return $started;
    }

    private function assertDeviceTenantDenied(OAuthIssuer $issuer, OAuthDeviceCode $row, Model $user, callable $resolve, string $message): void
    {
        try {
            $issuer->assertDeviceTenantAccess($row, $user, $resolve);
            $this->fail('应当拒绝：'.$message);
        } catch (OAuthException $exception) {
            $this->assertSame('access_denied', $exception->error);
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function tenantUser(bool $canAccess): TenantTestUser
    {
        $user = TenantTestUser::query()->create([
            'name' => $canAccess ? 'Tenant member' : 'Tenant outsider',
            'email' => $canAccess ? 'member'.uniqid().'@example.test' : 'outsider'.uniqid().'@example.test',
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
        $user->accessibleTenantKeys = $canAccess ? ['7'] : [];

        return $user;
    }

    /** @return array<string, mixed> */
    private function deviceOnlyClient(): array
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Device Client',
            'grant_types' => [self::DEVICE_GRANT, 'refresh_token'],
            'response_types' => [],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201)->json();
    }

    /** @param  array<string, mixed>  $client */
    private function startDevice(array $client): array
    {
        return $this->postJson('/oauth/device/code', [
            'client_id' => $client['client_id'],
            'scope' => 'read write offline_access',
        ])->assertOk()
            ->assertJsonStructure(['device_code', 'user_code', 'expires_in', 'interval'])
            ->json();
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

    private function actor(string $name = 'Device actor', string $email = 'device@example.test'): TestUser
    {
        return TestUser::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => 'test-only',
            'abilities' => ['manage_agent_tokens'],
        ]);
    }
}

/**
 * 最小租户模型：只用于断言租户归属判定，不需要真实数据表。
 */
final class TenantModel extends Model
{
    protected $guarded = [];

    public $timestamps = false;
}

/**
 * 带 HasTenants 能力的用户：可访问的租户由测试显式给出，模拟 CMF 的租户成员关系。
 */
final class TenantTestUser extends TestUser implements HasTenants
{
    /** @var list<string> */
    public array $accessibleTenantKeys = [];

    public function canAccessTenant(Model $tenant): bool
    {
        return in_array((string) $tenant->getKey(), $this->accessibleTenantKeys, true);
    }

    /** @return array<int, Model>|Collection */
    public function getTenants(Panel $panel): array|Collection
    {
        return [];
    }
}
