<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Sanctum\SanctumServiceProvider;
use Packstub\Agents\Ai\TurnTool;
use Packstub\Agents\Support\AgentTokens;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\TestPolicies\TestUserPolicy;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AgentTablePanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\AlternativeTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\ShadowTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\BareTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\ColumnVisibilityTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\LivewireColumnTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\RelationTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\TableTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\ConfigurableNameTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\DuplicateNameToolA;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\DuplicateNameToolB;
use Quansitech\Cmf\Agent\Tests\TestCase;
use Quansitech\Cmf\Agent\ToolRejection;
use ReflectionClass;
use ReflectionMethod;

/**
 * 阶段1：Filament Resource 只读工具自动生成 + 两层权限映射 + AgentAccess 实例兼容。
 */
final class ResourceToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return array_map(static fn (string $provider): string => $provider === AdminPanelProvider::class
            ? AgentTablePanelProvider::class : $provider, [...parent::getPackageProviders($app), SanctumServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.tool_log.enabled', false);

        $app['config']->set('cmf-agent.resource_tools', [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-tools-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-test/tool-name-bindings.json',
            'resources' => [
                TableTestResource::class => [
                    'tools' => ['list', 'get'],
                    'allowed_filters' => ['name'],
                    'per_page' => 5,
                    'per_page_max' => 10,
                ],
                // 阻断2：带关联字段的资源；显式 columns 里故意包含关联模型的隐藏字段 profile.secret。
                RelationTestResource::class => [
                    'tools' => ['list', 'get'],
                    'allowed_filters' => ['name'],
                    'columns' => ['name' => '名称', 'profile.bio' => '简介', 'profile.secret' => '密钥'],
                    'per_page' => 5,
                    'per_page_max' => 50,
                ],
            ],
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

        // flush() 只清进程内缓存；显式清理持久绑定文件以隔离用例（生产不删）。
        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();
    }

    // ---------------------------------------------------------------------
    // 生成器
    // ---------------------------------------------------------------------

    public function test_registry_generates_list_and_get_readonly_tools_with_expected_schema(): void
    {
        $classes = $this->generatedClasses();
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $relationSlug = ResourceToolRegistry::toolNamePrefix(RelationTestResource::class);

        // 默认白名单含 2 个 Resource（Table + Relation），每个生成 list/get => 4 个工具。
        $this->assertCount(4, $classes);

        $names = array_map(static fn (string $class): string => app($class)->name(), $classes);
        $this->assertEqualsCanonicalizing(
            [$slug.'_list', $slug.'_get', $relationSlug.'_list', $relationSlug.'_get'],
            $names,
        );

        $list = $this->toolByName($slug.'_list');
        $this->assertTrue($list->isReadOnly());

        $listSchema = $list->toArray()['inputSchema'] ?? [];
        $this->assertArrayHasKey('page', $listSchema['properties'] ?? []);
        $this->assertArrayHasKey('per_page', $listSchema['properties'] ?? []);
        $this->assertArrayHasKey('filters', $listSchema['properties'] ?? []);

        // 阻断4：per_page 上限被硬性封顶 50，配置的 per_page_max 不能抬高。
        $perPageProp = $listSchema['properties']['per_page'] ?? [];
        $this->assertLessThanOrEqual(50, $perPageProp['maximum'] ?? 50);

        $get = $this->toolByName($slug.'_get');
        $this->assertTrue($get->isReadOnly());
        $this->assertArrayHasKey('id', $get->toArray()['inputSchema']['properties'] ?? []);
    }

    public function test_registry_returns_nothing_when_disabled(): void
    {
        config(['cmf-agent.resource_tools' => [
            'enabled' => false,
            'resources' => [TableTestResource::class => []],
        ]]);

        $this->assertSame([], (new ResourceToolRegistry)->toolClasses());
    }

    public function test_registry_ignores_unknown_resource_class(): void
    {
        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-tools-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-test/tool-name-bindings.json',
            'resources' => ['App\\Missing\\NotAResource' => ['tools' => ['list']]],
        ]]);

        $this->assertSame([], (new ResourceToolRegistry)->toolClasses());
    }

    public function test_registry_generates_all_whitelisted_tools_then_filters_by_panel_at_request_time(): void
    {
        // 阻断3：同一面板同时含“提前登记(Table)”“稍后发现(Relation，同面板)”“始终未登记(Alternative)”。
        // 生成阶段不再依赖面板（避免丢失），请求期 resourceIsOnPanel() 收紧成员校验。
        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-tools-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-test/tool-name-bindings.json',
            'resources' => [
                TableTestResource::class => ['tools' => ['list', 'get']],
                RelationTestResource::class => ['tools' => ['list', 'get'], 'columns' => ['name' => '名称', 'profile.bio' => '简介']],
                AlternativeTestResource::class => ['tools' => ['list', 'get']],
            ],
        ]]);
        ResourceToolRegistry::flush();

        // 生成阶段：所有合法白名单资源都被生成（不因面板未 discover 而丢失工具）。
        $generatedNames = array_map(
            static fn (string $class): string => app($class)->name(),
            (new ResourceToolRegistry)->toolClasses(),
        );
        foreach ([TableTestResource::class, RelationTestResource::class, AlternativeTestResource::class] as $resource) {
            $this->assertContains(ResourceToolRegistry::toolNamePrefix($resource).'_list', $generatedNames, "生成阶段缺少 {$resource} 的 list 工具");
            $this->assertContains(ResourceToolRegistry::toolNamePrefix($resource).'_get', $generatedNames, "生成阶段缺少 {$resource} 的 get 工具");
        }

        // 请求期：面板成员校验只放行已注册到面板的资源。
        $actor = $this->actor();
        $this->actingAs($actor, 'web');

        $tableSlug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $relationSlug = ResourceToolRegistry::toolNamePrefix(RelationTestResource::class);
        $altSlug = ResourceToolRegistry::toolNamePrefix(AlternativeTestResource::class);

        $this->assertTrue($this->toolByName($tableSlug.'_list')->shouldRegister());
        $this->assertTrue($this->toolByName($relationSlug.'_get')->shouldRegister());
        $this->assertFalse($this->toolByName($altSlug.'_list')->shouldRegister());
        $this->assertFalse($this->toolByName($altSlug.'_get')->shouldRegister());
    }

    public function test_columns_are_derived_from_resource_table_columns_and_labels(): void
    {
        $columns = ResourceToolOptions::fromArray([])->columnsFor(TableTestResource::class);

        $this->assertArrayHasKey('name', $columns);
        $this->assertArrayHasKey('email', $columns);
        $this->assertSame('名称', $columns['name']);
        $this->assertSame('邮箱', $columns['email']);
        $this->assertArrayNotHasKey('password', $columns);
        $this->assertArrayNotHasKey('remember_token', $columns);
        // 表格没有的字段不应出现（旧实现会枚举整表带出 abilities 等）。
        $this->assertArrayNotHasKey('abilities', $columns);
    }

    public function test_default_columns_exclude_hidden_toggleable_and_unresolvable_columns(): void
    {
        // 阻断1：toggleable(isToggledHiddenByDefault:true) 默认隐藏列不应出现；
        // visibleOn() 这类依赖 livewire 无法安全解析的列应跳过（而不是带出）。
        $columns = ResourceToolOptions::fromArray([])->columnsFor(ColumnVisibilityTestResource::class);

        $this->assertArrayHasKey('name', $columns);
        $this->assertSame('名称', $columns['name']);
        $this->assertArrayNotHasKey('email', $columns);
        $this->assertArrayNotHasKey('abilities', $columns);
    }

    public function test_resource_without_table_falls_back_to_key_column(): void
    {
        // 阻断1：未覆写 table() 的资源应回退到确定的主键列，而不是“空列清单但记录仍带 id”。
        $columns = ResourceToolOptions::fromArray([])->columnsFor(BareTestResource::class);

        $this->assertSame(['id' => 'ID'], $columns);
    }

    public function test_explicit_columns_cannot_expose_password(): void
    {
        $columns = ResourceToolOptions::fromArray([
            'columns' => ['name' => '名称', 'password' => '密码'],
        ])->columnsFor(TableTestResource::class);

        $this->assertSame('名称', $columns['name']);
        $this->assertArrayNotHasKey('password', $columns);
    }

    public function test_per_page_max_is_hard_capped_at_fifty(): void
    {
        $options = ResourceToolOptions::fromArray(['per_page' => 500, 'per_page_max' => 500]);

        $this->assertSame(50, $options->perPageMax);
        $this->assertSame(50, $options->perPage);
        $this->assertSame(50, $options->resolvePerPage(999));
    }

    // ---------------------------------------------------------------------
    // MCP tools/list（注册层权限过滤）
    // ---------------------------------------------------------------------

    public function test_registration_uses_viewany_against_real_policy_signature(): void
    {
        // 阻断1：真实 Policy 的 view($user, $record) 签名下，注册层若用 view 传模型类名会缺参异常；
        // 现统一用 viewAny，因此 get 工具仍能注册并被列出。
        $user = $this->makeUser();
        Gate::policy(TestUser::class, TestUserPolicy::class);
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $u): bool => true);
        $this->actingAs($user, 'web');

        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $get = $this->toolByName($slug.'_get');

        $this->assertTrue($get->shouldRegister());

        $token = $user->createToken('Read', ['read'])->plainTextToken;
        $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
        $this->assertContains($slug.'_get', $names);
    }

    public function test_mcp_tools_list_contains_generated_tools_for_authorized_read_token(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $response = $this->listMcpTools($token)->assertOk();
        $names = $this->mcpToolNames($response);

        $this->assertContains($slug.'_list', $names);
        $this->assertContains($slug.'_get', $names);

        $listTool = collect($response->json('result.tools'))->firstWhere('name', $slug.'_list');
        $this->assertTrue($listTool['annotations']['readOnlyHint'] ?? false);
    }

    public function test_mcp_tools_list_hides_generated_tools_without_policy_permission(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $this->grantPolicies(viewAny: false, view: false);

        $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());

        $this->assertNotContains($slug.'_list', $names);
        $this->assertNotContains($slug.'_get', $names);
    }

    // ---------------------------------------------------------------------
    // MCP tools/call（执行层）
    // ---------------------------------------------------------------------

    public function test_mcp_list_returns_columns_and_scoped_records(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        TestUser::query()->create(['name' => 'Visible actor', 'email' => 'second@example.test', 'password' => 'test-only', 'abilities' => []]);
        TestUser::query()->create(['name' => 'Hidden', 'email' => 'hidden@example.test', 'password' => 'test-only', 'abilities' => []]);
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $response = $this->callMcpTool($token, $slug.'_list', ['page' => 1, 'per_page' => 2])
            ->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('name', $payload['columns']);
        $this->assertArrayHasKey('email', $payload['columns']);
        $this->assertArrayNotHasKey('password', $payload['columns']);
        $this->assertSame(2, $payload['total']);
        foreach ($payload['records'] as $record) {
            $this->assertSame('Visible actor', $record['name']);
            $this->assertArrayNotHasKey('password', $record);
            $this->assertArrayNotHasKey('remember_token', $record);
        }
    }

    public function test_get_returns_record_and_rejects_missing(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $response = $this->callMcpTool($token, $slug.'_get', ['id' => $actor->getKey()])
            ->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($actor->getKey(), $payload['record']['id']);
        $this->assertArrayNotHasKey('password', $payload['record']);

        $this->callMcpTool($token, $slug.'_get', ['id' => 999999])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '记录不存在或无权访问。');
    }

    public function test_mcp_get_excludes_hidden_attributes_on_related_models(): void
    {
        // 阻断2：关联模型自身的 $hidden（TestProfile.secret）必须参与最终响应过滤；
        // 公开关联字段 profile.bio 应保留。走真实 /mcp tools/call 入口。
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $actor->profile()->create(['bio' => '公开简介', 'secret' => '绝密']);

        $slug = ResourceToolRegistry::toolNamePrefix(RelationTestResource::class);

        $response = $this->callMcpTool($token, $slug.'_get', ['id' => $actor->getKey()])
            ->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('公开简介', $payload['record']['profile.bio'] ?? null);
        $this->assertArrayNotHasKey('profile.secret', $payload['record']);
        $this->assertArrayNotHasKey('secret', $payload['record']);
    }

    public function test_list_execution_layer_rechecks_viewany_even_after_registration(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $tool = $this->toolByName($slug.'_list');

        $allow = true;
        Gate::define('viewAny', static function (TestUser $user) use (&$allow): bool {
            return $allow;
        });

        $this->assertTrue($tool->shouldRegister());

        // 注册后权限被收紧：执行层必须再次拒绝。
        $allow = false;

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('无权访问该资源。');
        $this->invokeExecute($tool, new McpRequest(['page' => 1]));
    }

    public function test_get_execution_layer_rechecks_view_on_record(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $tool = $this->toolByName($slug.'_get');

        $allow = true;
        Gate::define('view', static function (TestUser $user, TestUser $record) use (&$allow): bool {
            return $allow;
        });

        $this->assertTrue($tool->shouldRegister());

        $allow = false;

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('无权查看该记录。');
        $this->invokeExecute($tool, new McpRequest(['id' => $actor->getKey()]));
    }

    public function test_list_execution_layer_rejects_disallowed_filter(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $tool = $this->toolByName($slug.'_list');

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('不允许的过滤字段：password');
        $this->invokeExecute($tool, new McpRequest(['filters' => ['password' => 'secret']]));
    }

    public function test_list_execution_layer_rejects_non_scalar_filter_value(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $tool = $this->toolByName($slug.'_list');

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('过滤字段 name 的值必须是标量。');
        $this->invokeExecute($tool, new McpRequest(['filters' => ['name' => ['x']]]));
    }

    public function test_tools_call_returns_sanitized_error_for_forbidden_filter(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $this->callMcpTool($token, $slug.'_list', ['filters' => ['password' => 'x']])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '不允许的过滤字段：password');
    }

    // ---------------------------------------------------------------------
    // 令牌 scope / 撤销（建议B：真实入口 /mcp）
    // ---------------------------------------------------------------------

    public function test_mcp_token_scope_limits_generated_tools_to_named_tool(): void
    {
        $actor = $this->actor();
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $token = $actor->createToken('Scoped', ['read', 'tool:'.$slug.'_list'])->plainTextToken;

        $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
        $this->assertContains($slug.'_list', $names);
        $this->assertNotContains($slug.'_get', $names);

        // 调用未被 tool:{name} 覆盖的工具应被令牌拒绝（服务端在协议层返回 400，工具不会执行）。
        $this->callMcpTool($token, $slug.'_get', ['id' => $actor->getKey()])
            ->assertStatus(400);
    }

    public function test_mcp_revoking_viewany_hides_generated_tools_at_real_entry(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $this->assertContains($slug.'_list', $this->mcpToolNames($this->listMcpTools($token)->assertOk()));

        // 仅撤销 viewAny（保留 view）：注册层 viewAny 拦截 => 工具从 tools/list 消失。
        $this->grantPolicies(viewAny: false, view: true);

        $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
        $this->assertNotContains($slug.'_list', $names);
        $this->assertNotContains($slug.'_get', $names);
    }

    public function test_mcp_revoking_view_only_keeps_tool_listed_but_blocks_execution_at_real_entry(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        // 仅撤销 view（保留 viewAny）：get 仍被列出（注册层用 viewAny），但执行层 view($user,$record) 拒绝。
        $this->grantPolicies(viewAny: true, view: false);

        $this->assertContains($slug.'_get', $this->mcpToolNames($this->listMcpTools($token)->assertOk()));

        $this->callMcpTool($token, $slug.'_get', ['id' => $actor->getKey()])
            ->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '无权查看该记录。');
    }

    public function test_mcp_write_only_token_cannot_list_or_call_read_only_generated_tool(): void
    {
        // read 与 write 相互独立：write-only 令牌不能列出或调用只读生成工具。
        $actor = $this->actor();
        $token = $actor->createToken('Write', ['write'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $this->assertNotContains($slug.'_list', $this->mcpToolNames($this->listMcpTools($token)->assertOk()));

        $this->callMcpTool($token, $slug.'_list', ['page' => 1])->assertStatus(400);
    }

    // ---------------------------------------------------------------------
    // 去重与聊天/令牌工具清单
    // ---------------------------------------------------------------------

    public function test_hand_written_tool_wins_name_conflict_against_generated_tool(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        config([
            'cmf-agent.test_tool_name' => $slug.'_list',
            'cmf-agent.tools' => [ConfigurableNameTool::class],
        ]);

        $classes = AgentPlugin::toolClasses();
        $names = array_map(static fn (string $class): string => app($class)->name(), $classes);

        $this->assertContains(ConfigurableNameTool::class, $classes);

        $listTools = array_values(array_filter(
            $classes,
            static fn (string $class): bool => app($class)->name() === $slug.'_list',
        ));
        $this->assertSame([ConfigurableNameTool::class], $listTools);

        // 同名被手写工具占用后，仅生成 get 工具仍保留。
        $this->assertContains($slug.'_get', $names);
    }

    public function test_three_way_name_conflict_prefers_host_config(): void
    {
        // 阻断4：三路同名时优先级 宿主配置 > 自动发现 > 生成。
        config([
            'cmf-agent.test_tool_name' => 'dup-name',
            'cmf-agent.test_dup_tool_name' => 'dup-name',
        ]);

        $method = new ReflectionMethod(AgentPlugin::class, 'rejectDuplicateToolNames');
        $method->setAccessible(true);

        $result = $method->invoke(
            null,
            [DuplicateNameToolA::class],   // discovered
            [ConfigurableNameTool::class], // configured
            [DuplicateNameToolB::class],   // generated
        );

        $this->assertSame([ConfigurableNameTool::class], $result);
    }

    public function test_chat_tool_list_includes_generated_tools(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $names = collect(app(Assistant::class)->tools())
            ->filter(static fn ($tool): bool => $tool instanceof TurnTool)
            ->map(static fn (TurnTool $tool): string => $tool->name())
            ->values()->all();

        $this->assertContains($slug.'_list', $names);
        $this->assertContains($slug.'_get', $names);
    }

    public function test_chat_tool_list_excludes_unauthorized_generated_tools(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $this->grantPolicies(viewAny: false, view: false);
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $names = collect(app(Assistant::class)->tools())
            ->filter(static fn ($tool): bool => $tool instanceof TurnTool)
            ->map(static fn (TurnTool $tool): string => $tool->name())
            ->values()->all();

        $this->assertNotContains($slug.'_list', $names);
        $this->assertNotContains($slug.'_get', $names);
    }

    public function test_agent_access_tool_source_lists_generated_tools_natively(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        // Packstub 令牌勾选页的数据源：对每个工具 class-string 做 app($class)。
        // 生成的是真实类，因此这里不会因实例而崩溃，且能列出生成工具。
        $available = AgentTokens::availableTools();

        $this->assertArrayHasKey($slug.'_list', $available);
        $this->assertArrayHasKey($slug.'_get', $available);
        $this->assertTrue($available[$slug.'_list']['readOnly']);
        $this->assertTrue($available[$slug.'_get']['readOnly']);
    }

    public function test_agent_access_tool_source_excludes_unauthorized_generated_tools(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        $this->grantPolicies(viewAny: false, view: false);
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $available = AgentTokens::availableTools();

        $this->assertArrayNotHasKey($slug.'_list', $available);
        $this->assertArrayNotHasKey($slug.'_get', $available);
    }

    // ---------------------------------------------------------------------
    // 运行时缓存（建议A）
    // ---------------------------------------------------------------------

    public function test_existing_generated_cache_is_reused_across_calls(): void
    {
        $first = $this->generatedClasses();
        ResourceToolRegistry::flush();
        $second = $this->generatedClasses();

        $this->assertSame($first, $second);
        $this->assertCount(4, $second);

        foreach ($second as $class) {
            $this->assertTrue(class_exists($class));
        }
    }

    public function test_read_only_cache_directory_fails_closed(): void
    {
        $dir = sys_get_temp_dir().'/cmf-agent-tools-ro-'.bin2hex(random_bytes(6));

        if (! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            $this->markTestSkipped('无法创建临时目录。');
        }

        @chmod($dir, 0555);

        try {
            if (is_writable($dir)) {
                $this->markTestSkipped('当前身份对目录仍可写（可能是 root），跳过只读目录测试。');
            }

            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $dir,
                'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-test/tool-name-bindings.json',
                'resources' => [TableTestResource::class => ['tools' => ['list', 'get']]],
            ]]);
            ResourceToolRegistry::flush();

            // 生成会失败但被捕获，工具集为空而非阻断面板。
            $this->assertSame([], (new ResourceToolRegistry)->toolClasses());
        } finally {
            @chmod($dir, 0755);
            @rmdir($dir);
        }
    }

    // ---------------------------------------------------------------------
    // 阻断1（第四轮）：默认列在真实 livewire（列表页）上下文里求值
    // ---------------------------------------------------------------------

    public function test_default_columns_resolve_against_real_livewire_and_keep_page_bound_columns(): void
    {
        // 阻断1：默认列推导必须在真实 HasTable（资源列表页）上下文里求值，而不是未绑定 livewire 的裸 Table。
        // 依赖 livewire 的 label 闭包应得到真实页面取值（而不是退回字段名）；仅当前列表页可见的列应保留。
        $columns = ResourceToolOptions::fromArray([])->columnsFor(LivewireColumnTestResource::class);

        $this->assertArrayHasKey('name', $columns);
        $this->assertSame('名称', $columns['name']);
        $this->assertArrayHasKey('email', $columns);
        $this->assertSame('邮箱@ListLivewireColumns', $columns['email']);
        // 仅在别的 livewire 上可见 => 应被排除。
        $this->assertArrayNotHasKey('abilities', $columns);
        $this->assertArrayHasKey('id', $columns);
    }

    // ---------------------------------------------------------------------
    // 阻断2（第四轮）：末段结构化值只允许标量 / null
    // ---------------------------------------------------------------------

    public function test_serialize_rejects_structured_leaf_values(): void
    {
        // 阻断2：末段值是数组（abilities 的 array cast）或整块关联对象（profile 的 Model）时不得原样进入响应；
        // 标量关联字段（profile.bio）应保留。
        config(['cmf-agent.resource_tools.resources' => [
            RelationTestResource::class => [
                'tools' => ['list', 'get'],
                'columns' => ['name' => '名称', 'abilities' => '能力', 'profile' => '档案', 'profile.bio' => '简介'],
            ],
        ]]);
        ResourceToolRegistry::flush();

        $record = $this->makeUser();
        $record->profile()->create(['bio' => '公开简介', 'secret' => '绝密']);
        $this->actingAs($record, 'web');

        $tool = $this->toolByName(ResourceToolRegistry::toolNamePrefix(RelationTestResource::class).'_get');

        $method = new ReflectionMethod($tool, 'serialize');
        $method->setAccessible(true);
        $row = $method->invoke($tool, $record->fresh());

        $this->assertSame('Visible actor', $row['name']);
        $this->assertSame('公开简介', $row['profile.bio']);
        $this->assertArrayNotHasKey('abilities', $row);
        $this->assertArrayNotHasKey('profile', $row);
    }

    // ---------------------------------------------------------------------
    // 阻断2（第四轮）：结构化叶值（JSON cast / 整条关联）经真实 /mcp 不得整块泄露
    // ---------------------------------------------------------------------

    public function test_mcp_get_rejects_structured_leaf_values(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $actor->profile()->create(['bio' => '公开简介', 'secret' => '绝密']);

        config(['cmf-agent.resource_tools.resources' => [
            RelationTestResource::class => [
                'tools' => ['list', 'get'],
                'allowed_filters' => ['name'],
                'columns' => [
                    'name' => '名称',
                    'profile.bio' => '简介',
                    'profile.secret' => '密钥',
                    'abilities' => '能力',
                    'profile' => '档案',
                ],
            ],
        ]]);
        ResourceToolRegistry::flush();

        $slug = ResourceToolRegistry::toolNamePrefix(RelationTestResource::class);
        $response = $this->callMcpTool($token, $slug.'_get', ['id' => $actor->getKey()])
            ->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $record = $payload['record'];

        // 标量关联字段保留；JSON cast 数组、整条关联模型、关联隐藏字段都不得出现。
        $this->assertSame('公开简介', $record['profile.bio'] ?? null);
        $this->assertArrayNotHasKey('abilities', $record);
        $this->assertArrayNotHasKey('profile', $record);
        $this->assertArrayNotHasKey('profile.secret', $record);
        $this->assertArrayNotHasKey('secret', $record);
        // 隐藏值不得以被 JSON 化的整块形式出现。
        $this->assertStringNotContainsString('绝密', (string) $response->json('result.content.0.text'));
    }

    // ---------------------------------------------------------------------
    // 阻断3（第四轮）：面板外同名资源不得抢占面板内合法工具（真实 /mcp tools/list）
    // ---------------------------------------------------------------------

    public function test_offpanel_same_name_candidate_does_not_steal_panel_tool_at_mcp_list(): void
    {
        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-tools-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-test/tool-name-bindings.json',
            'resources' => [
                TableTestResource::class => ['tools' => ['list', 'get'], 'allowed_filters' => ['name']],
                RelationTestResource::class => ['tools' => ['list', 'get'], 'columns' => ['name' => '名称', 'profile.bio' => '简介']],
                AlternativeTestResource::class => ['tools' => ['list', 'get']],
                // 与 TableTestResource 同 slug / 同工具名，但未登记到面板。
                ShadowTestResource::class => ['tools' => ['list', 'get']],
            ],
        ]]);
        ResourceToolRegistry::flush();

        // 面板资源就绪后的“严格交集 → 去重 → 写入 Packstub”路径（AgentPlugin::bootUsing 即调用此方法）。
        $panel = \Filament\Facades\Filament::getPanel('admin');
        \Packstub\Agents\Facades\Agents::useTools(AgentPlugin::toolClasses($panel));

        $user = $this->actor();
        $token = $user->createToken('Read', ['read'])->plainTextToken;
        $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());

        $tableSlug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $relationSlug = ResourceToolRegistry::toolNamePrefix(RelationTestResource::class);
        $altSlug = ResourceToolRegistry::toolNamePrefix(AlternativeTestResource::class);

        // 面板内资源工具齐备。
        $this->assertContains($tableSlug.'_list', $names);
        $this->assertContains($tableSlug.'_get', $names);
        $this->assertContains($relationSlug.'_list', $names);
        $this->assertContains($relationSlug.'_get', $names);
        // 始终未登记的资源不出现。
        $this->assertNotContains($altSlug.'_list', $names);
        $this->assertNotContains($altSlug.'_get', $names);
        // 面板外同名候选没有把面板内工具挤成重复/占位：每个工具名唯一。
        $this->assertSame(array_values(array_unique($names)), $names);

        // 第五轮（修复项3）：生成期已保证工具名全局唯一——同 slug 跨资源按白名单顺序追加稳定后缀。
        // 因此注册期超集（未做面板交集）里 TableTestResource 与 ShadowTestResource 也不再撞名，
        // 面板外同名候选在 AgentTokens::availableTools()（按名做 key）处无法互相覆盖。
        $supersetNames = array_map(static fn (string $class): string => app($class)->name(), AgentPlugin::toolClasses($panel, allowUndiscoveredPanel: true));
        $this->assertSame(array_values(array_unique($supersetNames)), $supersetNames, '注册期超集的生成工具名也必须唯一');

        // 修复后真正写入 Packstub 的工具清单不得有任何重名。
        $finalNames = array_map(static fn (string $class): string => app($class)->name(), \Packstub\Agents\Facades\Agents::toolClasses());
        $this->assertSame(array_values(array_unique($finalNames)), $finalNames);
    }

    // ---------------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------------

    /**
     * @return list<class-string<CmfAgentTool>>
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

    private function makeUser(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Visible actor',
            'email' => 'table@example.test',
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }

    private function grantPolicies(bool $viewAny = true, bool $view = true): void
    {
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => true);
        Gate::define('viewAny', static fn (TestUser $user): bool => $viewAny);
        Gate::define('view', static fn (TestUser $user, ?TestUser $record = null): bool => $view);
    }

    private function actor(): TestUser
    {
        $this->grantPolicies();

        return $this->makeUser();
    }

    private function listMcpTools(string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callMcpTool(string $token, string $tool, array $arguments): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ], [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    /**
     * @return list<string>
     */
    private function mcpToolNames(TestResponse $response): array
    {
        return array_values(array_map(
            static fn (array $tool): string => (string) ($tool['name'] ?? ''),
            (array) $response->json('result.tools'),
        ));
    }

    // ---------------------------------------------------------------------
    // 第六轮：columns_bypass 运行时接线 + 全局/资源 per_page_max 取 min
    // ---------------------------------------------------------------------

    public function test_global_columns_bypass_is_stripped_from_columns_and_records(): void
    {
        // 全局 resource_tools.columns_bypass 必须对每个资源生效，且 list/get 各个出口都不得输出。
        config(['cmf-agent.resource_tools.columns_bypass' => ['email']]);
        ResourceToolRegistry::flush();

        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $slug = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);

        $response = $this->callMcpTool($token, $slug.'_list', ['page' => 1])
            ->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('email', $payload['columns'], '被 columns_bypass 命中的列不得出现在列清单');
        $this->assertArrayHasKey('name', $payload['columns'], '未命中的列应保留');
        foreach ($payload['records'] as $record) {
            $this->assertArrayNotHasKey('email', $record, '被 columns_bypass 命中的字段不得出现在记录里');
        }

        $get = $this->callMcpTool($token, $slug.'_get', ['id' => $actor->getKey()])
            ->assertOk()->assertJsonPath('result.isError', false);
        $one = json_decode($get->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('name', $one['record']);
        $this->assertArrayNotHasKey('email', $one['record'], 'get 出口同样不得输出被 bypass 字段');
    }

    public function test_columns_bypass_matches_nested_paths(): void
    {
        $options = ResourceToolOptions::fromArray(['columns_bypass' => ['profile.secret', 'meta.internal']]);

        $this->assertTrue($options->columnsBypassHits('profile.secret'), '精确段命中');
        $this->assertTrue($options->columnsBypassHits('profile.secret.value'), '子路径继承命中');
        $this->assertFalse($options->columnsBypassHits('profile.bio'), '未命中相邻字段');
        $this->assertFalse($options->columnsBypassHits('metainternal'), '仅整段相等才算命中');
    }

    public function test_global_per_page_max_clamps_resource_limit(): void
    {
        config(['cmf-agent.resource_tools.per_page_max' => 3]);
        $options = ResourceToolOptions::fromArray(['per_page' => 100, 'per_page_max' => 50]);

        $this->assertSame(3, $options->perPageMax, '全局 per_page_max 应压过资源级上限');
        $this->assertSame(3, $options->resolvePerPage(999));
    }

    public function test_resource_discovery_isolates_one_throwing_resource_and_keeps_healthy_one(): void
    {
        config([
            'cmf-agent.resource_tools.enabled' => true,
            'cmf-agent.resource_tools.write_tools.enabled' => true,
            'cmf-agent.resource_tools.resources' => [
                \Quansitech\Cmf\Agent\Tests\Fixtures\Resources\ThrowingQueryTestResource::class => ['tools' => ['list', 'get', 'update']],
                TableTestResource::class => ['tools' => ['list', 'get']],
            ],
        ]);
        ResourceToolRegistry::flush();

        try {
            $registry = app(ResourceToolRegistry::class);
            $classes = $registry->toolClasses(true);
            $names = array_map(static fn (string $class): string => (new $class)->name(), $classes);

            $healthy = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
            $broken = ResourceToolRegistry::toolNamePrefix(\Quansitech\Cmf\Agent\Tests\Fixtures\Resources\ThrowingQueryTestResource::class);

            // 健康资源必须照常发现，不因另一个资源查询抛错而整体消失。
            $this->assertContains($healthy.'_list', $names);
            $this->assertContains($healthy.'_get', $names);
            // 抛错资源无法安全判定主键，只跳过它的 get/update，不连累其它资源。
            $this->assertNotContains($broken.'_get', $names);
            $this->assertNotContains($broken.'_update', $names);
        } finally {
            ResourceToolRegistry::flush();
        }
    }

}
