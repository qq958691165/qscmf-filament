<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\SanctumServiceProvider;
use Laravel\Mcp\Request as McpRequest;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\WritableItem;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\WriteTestPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\TableTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\WritableTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * 宿主没有定义粗粒度 read / write Gate 时的安全放行回归。
 *
 * 语义：宿主未定义 read/write 时，AgentPlugin 的 authorizeUsing 必须回落为“已认证 actor 可过”
 * 粗粒度能力位；真正把关仍由令牌 ability、每资源 create/update/viewAny/view Gate、
 * 逐工具 tool:{name} 授权承担。宿主显式定义了 read/write 时仍以宿主结果为准。
 */
final class AgentPluginCoarseAbilityFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return array_map(static fn (string $provider): string => $provider === \Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider::class
            ? WriteTestPanelProvider::class : $provider, [...parent::getPackageProviders($app), SanctumServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.tool_log.enabled', false);
        $app['config']->set('cmf-agent.resource_tools', [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-ability-fallback',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-ability-fallback/tool-name-bindings.json',
            'resources' => [
                WritableTestResource::class => ['tools' => ['list', 'get', 'create', 'update'], 'write_fields_include' => ['slug']],
                TableTestResource::class => ['tools' => ['list', 'get', 'create', 'update']],
            ],
            'write_tools' => ['enabled' => true, 'require_explicit_scope' => true],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();

        // 关键：宿主未定义 read / write Gate。粗粒度能力位必须回落为已认证 actor 可过。
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => true);
        Gate::define('viewAny', static fn (TestUser $user, mixed $record = null): bool => true);
        Gate::define('view', static fn (TestUser $user, mixed $record = null): bool => true);
        Gate::define('create', static fn (TestUser $user, mixed $record = null): bool => $record === WritableItem::class);
        Gate::define('update', static fn (TestUser $user, mixed $record = null): bool => $record === WritableItem::class || $record instanceof WritableItem);
    }

    public function test_write_tools_are_registered_for_tokens_with_explicit_tool_scope_without_host_write_gate(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $actor = $this->actor();
        $this->actingAs($actor, 'web');

        $classes = array_map(static fn (string $class): string => app($class)->name(), AgentPlugin::toolClasses());
        $names = [];

        foreach (AgentPlugin::toolClasses() as $class) {
            $tool = app($class);

            if ($tool->shouldRegister()) {
                $names[] = $tool->name();
            }
        }

        $this->assertContains($slug.'_list', $names);
        $this->assertContains($slug.'_get', $names);
        $this->assertContains($slug.'_create', $names);
        $this->assertContains($slug.'_update', $names);

        // 显式 tool:{name}（含写工具）的令牌能真正使用工具。
        $token = $actor->createToken('scoped', [
            'read', 'write', 'tool:'.$slug.'_create', 'tool:'.$slug.'_update', 'tool:'.$slug.'_get',
        ])->plainTextToken;

        $createResp = $this->callMcpTool($token, $slug.'_create', [
            'slug' => 'coarse-fallback',
            'title' => '粗粒度放行',
            'status' => 'draft',
        ]);
        $createResp->assertOk();
        $createText = (string) $createResp->json('result.content.0.text');
        $created = json_decode($createText, true);

        $this->assertIsArray($created);
        $id = (int) $created['id'];
        $this->assertGreaterThan(0, $id);

        $updateResp = $this->callMcpTool($token, $slug.'_update', [
            'id' => $id,
            'title' => '已更新',
            'expected_snapshot' => $created['snapshot'],
            'expected_version' => $created['version'],
        ]);
        $updateResp->assertOk();
        $updated = json_decode((string) $updateResp->json('result.content.0.text'), true);
        $this->assertIsArray($updated);
        $this->assertSame('已更新', $updated['record']['title']);

        $this->assertSame('已更新', WritableItem::query()->findOrFail($id)->title);
    }

    public function test_resource_without_create_permission_still_hides_write_tool_without_host_gate(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');

        $prefix = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $names = [];

        foreach (AgentPlugin::toolClasses() as $class) {
            $tool = app($class);

            if ($tool->shouldRegister()) {
                $names[] = $tool->name();
            }
        }

        $this->assertContains($prefix.'_list', $names);
        $this->assertContains($prefix.'_get', $names);
        $this->assertNotContains($prefix.'_create', $names, '无 create 权限的资源不得注册写工具。');
        $this->assertNotContains($prefix.'_update', $names, '无 update 权限的资源不得注册写工具。');
    }

    public function test_host_defined_write_gate_still_takes_precedence(): void
    {
        // 宿主显式定义 write Gate 时必须以宿主结果为准：即便令牌带 write，也不得回落放行。
        Gate::define('write', static fn (TestUser $user): bool => false);

        $actor = $this->actor();
        $this->actingAs($actor, 'web');

        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $names = [];

        foreach (AgentPlugin::toolClasses() as $class) {
            $tool = app($class);

            if ($tool->shouldRegister()) {
                $names[] = $tool->name();
            }
        }

        $this->assertNotContains($slug.'_create', $names);
        $this->assertNotContains($slug.'_update', $names);
    }

    private function actor(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Visible actor',
            'email' => 'fallback@example.test',
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }

    private function callMcpTool(string $token, string $tool, array $arguments): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
        ]);
    }
}
