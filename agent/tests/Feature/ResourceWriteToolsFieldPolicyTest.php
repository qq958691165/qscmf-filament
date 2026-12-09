<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\WritableItem;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\WriteTestPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\WritableTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;
use Quansitech\Cmf\Agent\ToolRejection;
use ReflectionClass;
use ReflectionMethod;

/**
 * 写工具字段策略回归：locked_fields（不可修改字段）与 field_descriptions（MCP schema 字段说明）。
 */
final class ResourceWriteToolsFieldPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return array_map(static fn (string $provider): string => $provider === AdminPanelProvider::class
            ? WriteTestPanelProvider::class : $provider, [...parent::getPackageProviders($app), SanctumServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.tool_log.enabled', false);
        $app['config']->set('cmf-agent.resource_tools', self::baseConfig());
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

        WritableItem::$connectionOverride = null;
        WritableItem::$hideHiddenTitle = false;
        WritableItem::$emptyFillable = false;
        WritableTestResource::$queryConnectionOverride = null;
        WritableTestResource::$projectionOverride = null;
        WritableTestResource::$breakTable = false;
    }

    public function test_locked_fields_are_absent_from_write_schema_but_present_in_read_columns(): void
    {
        $this->setResourceConfig(['locked_fields' => ['title']]);

        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'];
        $update = $this->toolByName($slug.'_update')->toArray()['inputSchema']['properties'];

        $this->assertArrayNotHasKey('title', $create);
        $this->assertArrayNotHasKey('title', $update);

        foreach (['body', 'quantity', 'status', 'sku'] as $field) {
            $this->assertArrayHasKey($field, $create);
            $this->assertArrayHasKey($field, $update);
        }

        // 读侧不受字段策略影响：list/get 的列仍能返回被锁字段。
        $options = ResourceToolOptions::fromArray([
            'tools' => ['list', 'get'],
            'locked_fields' => ['title'],
        ]);

        $this->assertArrayHasKey('title', $options->columnsFor(WritableTestResource::class));
    }

    public function test_locked_field_in_payload_is_rejected_with_diagnostic_message(): void
    {
        $this->setResourceConfig(['locked_fields' => ['title']]);

        $create = $this->toolByName(ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create');
        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($create, new McpRequest([
                'title' => '不允许写入',
                'status' => 'draft',
            ]));
            $this->fail('locked 字段本应被拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('字段 [title] 已被配置为只读，不能通过 Agent 修改。', $e->getMessage());
        }

        $this->assertSame(0, WritableItem::query()->count());
    }

    public function test_locked_fields_win_over_include_with_warning(): void
    {
        Log::spy();

        $this->setResourceConfig([
            'write_fields_include' => ['slug'],
            'locked_fields' => ['slug'],
        ]);

        $props = $this->toolByName(
            ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create',
        )->toArray()['inputSchema']['properties'];

        $this->assertArrayNotHasKey('slug', $props);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'slug'));
    }

    public function test_operation_specific_locks_apply_only_to_their_operation(): void
    {
        $this->setResourceConfig([
            'locked_fields_on_create' => ['body'],
            'locked_fields_on_update' => ['status'],
        ]);

        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'];
        $update = $this->toolByName($slug.'_update')->toArray()['inputSchema']['properties'];

        $this->assertArrayNotHasKey('body', $create);
        $this->assertArrayHasKey('status', $create);
        $this->assertArrayNotHasKey('status', $update);
        $this->assertArrayHasKey('body', $update);
    }

    public function test_field_descriptions_prefer_config_and_fall_back_to_helper_text(): void
    {
        $this->setResourceConfig([
            'field_descriptions' => [
                'title' => '  <b>标题</b>   说明  ',
                'body' => 123, // 非字符串配置忽略
                'quantity' => str_repeat('长', 200),
            ],
        ]);

        $props = $this->toolByName(
            ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create',
        )->toArray()['inputSchema']['properties'];

        $this->assertSame('标题 说明', $props['title']['description']);
        $this->assertArrayNotHasKey('description', $props['body']);
        $this->assertSame(160, mb_strlen($props['quantity']['description']));

        // 无配置描述时回退表单 helperText（夹具中 sku 配了 helperText）。
        $this->assertSame('SKU 需全局唯一', $props['sku']['description']);

        // 既无配置也无 helperText 时不写 description 键。
        $this->assertArrayNotHasKey('description', $props['is_active']);
    }

    public function test_config_description_overrides_helper_text_and_is_sanitized(): void
    {
        $this->setResourceConfig([
            'field_descriptions' => ['title' => '<script>alert(1)</script>  标题   提示'],
        ]);

        $props = $this->toolByName(
            ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create',
        )->toArray()['inputSchema']['properties'];

        // 配置优先于夹具里 title 的 helperText「文章标题 <b>必填</b>」，且去标签/折叠空白。
        $this->assertSame('alert(1) 标题 提示', $props['title']['description']);
    }

    // ---------------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function baseConfig(array $overrides = []): array
    {
        return [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-field-policy-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-field-policy-test/tool-name-bindings.json',
            'resources' => [
                WritableTestResource::class => array_merge([
                    'tools' => ['list', 'get', 'create', 'update'],
                    'per_page' => 5,
                    'per_page_max' => 10,
                ], $overrides),
            ],
            'write_tools' => [
                'enabled' => true,
                'require_explicit_scope' => true,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function setResourceConfig(array $overrides): void
    {
        config(['cmf-agent.resource_tools' => self::baseConfig($overrides)]);
        ResourceToolRegistry::flush();
    }

    /**
     * @return list<class-string>
     */
    private function generatedClasses(): array
    {
        return array_values(array_filter(
            AgentPlugin::toolClasses(),
            static fn (string $class): bool => str_starts_with($class, 'Quansitech\\Cmf\\Agent\\Generated\\'),
        ));
    }

    private function toolByName(string $name): CmfAgentTool
    {
        foreach ($this->generatedClasses() as $class) {
            $tool = app($class);

            if ($tool->name() === $name) {
                return $tool;
            }
        }

        $this->fail("未找到自动生成的工具：{$name}");
    }

    private function invokeExecute(CmfAgentTool $tool, McpRequest $request): array
    {
        $method = new ReflectionMethod($tool, 'execute');
        $method->setAccessible(true);

        return $method->invoke($tool, $request);
    }

    private function actor(): TestUser
    {
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => true);
        Gate::define('viewAny', static fn (TestUser $user, mixed $record = null): bool => true);
        Gate::define('view', static fn (TestUser $user, mixed $record = null): bool => true);
        Gate::define('write', static fn (TestUser $user): bool => true);
        Gate::define('create', static fn (TestUser $user, mixed $record = null): bool => true);
        Gate::define('update', static fn (TestUser $user, mixed $record = null): bool => true);

        return TestUser::query()->create([
            'name' => 'Field policy actor',
            'email' => 'field-policy@example.test',
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }
}
