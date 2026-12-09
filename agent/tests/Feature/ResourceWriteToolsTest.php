<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Sanctum\SanctumServiceProvider;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceAgentTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions;
use Quansitech\Cmf\Agent\ResourceTools\ResourceUpdateTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\ResourceTools\Support\FormFieldInspector;
use Quansitech\Cmf\Agent\ResourceTools\Support\RecordSnapshot;
use Filament\Facades\Filament;
use Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\WritableItem;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\DefaultWritableTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\WriteTestPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\WritableTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;
use Quansitech\Cmf\Agent\ToolRejection;
use ReflectionClass;
use ReflectionMethod;

/**
 * 阶段3：Filament Resource 写工具（create / update）自动生成 + 三层权限 + MCP 逐工具授权。
 */
final class ResourceWriteToolsTest extends TestCase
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

        $app['config']->set('cmf-agent.resource_tools', [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-write-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-write-test/tool-name-bindings.json',
            'resources' => [
                WritableTestResource::class => [
                    'tools' => ['list', 'get', 'create', 'update'],
                    'per_page' => 5,
                    'per_page_max' => 10,
                ],
            ],
            'write_tools' => [
                'enabled' => true,
                'require_explicit_scope' => true,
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

        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();

        // 复位测试开关，避免跨用例泄漏（尤其是命名连接相关开关）。
        WritableItem::$connectionOverride = null;
        WritableItem::$hideHiddenTitle = false;
        WritableItem::$emptyFillable = false;
        WritableItem::$keyProjectionScope = false;
        WritableTestResource::$queryConnectionOverride = null;
        WritableTestResource::$projectionOverride = null;
        WritableTestResource::$breakTable = false;
    }

    // ---------------------------------------------------------------------
    // 生成与开关
    // ---------------------------------------------------------------------

    public function test_registry_generates_four_tools_when_write_enabled(): void
    {
        $classes = $this->generatedClasses();
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

        $names = array_map(static fn (string $class): string => app($class)->name(), $classes);

        $this->assertCount(4, $classes);
        $this->assertEqualsCanonicalizing(
            [$slug.'_list', $slug.'_get', $slug.'_create', $slug.'_update'],
            $names,
        );
    }

    public function test_write_kinds_are_dropped_when_write_tools_disabled(): void
    {
        config(['cmf-agent.resource_tools.write_tools.enabled' => false]);

        $options = ResourceToolOptions::fromArray(['tools' => ['list', 'get', 'create', 'update']]);

        $this->assertSame(['list', 'get'], $options->tools);
    }

    public function test_write_tool_schema_excludes_unsafe_fields_and_is_not_readonly(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

        $create = $this->toolByName($slug.'_create')->toArray();
        $update = $this->toolByName($slug.'_update')->toArray();
        $list = $this->toolByName($slug.'_list')->toArray();

        // 可写字段：title/body/quantity/is_active/status/sku（均可见列 + fillable + 安全表单）
        foreach (['title', 'body', 'quantity', 'is_active', 'status', 'sku'] as $field) {
            $this->assertArrayHasKey($field, $create['inputSchema']['properties']);
        }

        // 危险字段：hidden 敏感、关系型 Select、FileUpload、非 fillable、disabled 一律不进 schema
        foreach (['secret', 'category_id', 'attachment', 'not_fillable', 'locked'] as $field) {
            $this->assertArrayNotHasKey($field, $create['inputSchema']['properties']);
        }

        // update 额外带 id 与 expected_updated_at
        $this->assertArrayHasKey('id', $update['inputSchema']['properties']);
        $this->assertArrayHasKey('expected_updated_at', $update['inputSchema']['properties']);

        // 写工具不得带 IsReadOnly（否则聊天侧不会进入审批）
        $this->assertFalse((bool) ($create['annotations']['readOnlyHint'] ?? false));
        $this->assertFalse((bool) ($update['annotations']['readOnlyHint'] ?? false));
        $this->assertTrue((bool) ($list['annotations']['readOnlyHint'] ?? false));
    }

    // ---------------------------------------------------------------------
    // 注册层权限（write / create / update）
    // ---------------------------------------------------------------------

    public function test_write_tool_is_not_registered_without_write_ability(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');
        $user = $this->makeUser();
        $this->actingAs($user, 'web');

        // 有写能力 + viewAny + create → 注册
        $this->grantPolicies();
        $this->assertTrue($create->shouldRegister());

        // 缺 write 能力 → 整类不注册（即使 create 有权限）
        $this->grantPolicies(write: false);
        $this->assertFalse($create->shouldRegister());
    }

    public function test_create_and_update_registration_require_their_gate_ability(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');
        $update = $this->toolByName($slug.'_update');
        $user = $this->makeUser();
        $this->actingAs($user, 'web');

        // write 有、create/update 各自有
        $this->grantPolicies();
        $this->assertTrue($create->shouldRegister());
        $this->assertTrue($update->shouldRegister());

        // write 有但 create 拒 → create 不注册，update 仍注册
        $this->grantPolicies(create: false);
        $this->assertFalse($create->shouldRegister());
        $this->assertTrue($update->shouldRegister());

        // write 有但 update 拒 → update 不注册
        $this->grantPolicies(update: false);
        $this->assertFalse($update->shouldRegister());
    }

    // ---------------------------------------------------------------------
    // 执行层：create
    // ---------------------------------------------------------------------

    public function test_create_execute_persists_and_returns_record(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $user = $this->actor();
        $this->actingAs($user, 'web');

        $result = $this->invokeExecute($create, new McpRequest([
            'title' => '你好世界',
            'body' => '正文',
            'quantity' => 3,
            'is_active' => true,
            'status' => 'draft',
        ]));

        $this->assertIsInt($result['id']);
        $this->assertSame('你好世界', $result['record']['title']);
        // create 成功后并发版本初始化为 1。
        $this->assertSame(1, $result['version']);

        $row = WritableItem::query()->findOrFail($result['id']);
        $this->assertSame('你好世界', $row->title);
        $this->assertSame(3, (int) $row->quantity);
        $this->assertTrue((bool) $row->is_active);
        $this->assertSame('draft', $row->status);

        // 生成记录后，只读 get 工具可读到它（读写同一份数据）
        $get = $this->toolByName($slug.'_get');
        $fetched = $this->invokeExecute($get, new McpRequest(['id' => $result['id']]));
        $this->assertSame('你好世界', $fetched['record']['title']);
        // get 与 list 都回传并发版本（写工具启用时），供客户端作为 expected_version 使用。
        $this->assertSame(1, $fetched['version']);
        $listed = $this->invokeExecute($this->toolByName($slug.'_list'), new McpRequest([]));
        $this->assertSame(1, $listed['records'][0]['version']);
    }

    public function test_create_is_denied_when_create_gate_denies(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $user = $this->actor(create: false);
        $this->actingAs($user, 'web');

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('无权创建该资源。');

        $this->invokeExecute($create, new McpRequest(['title' => 'x', 'status' => 'draft']));
    }

    // ---------------------------------------------------------------------
    // 执行层：update
    // ---------------------------------------------------------------------

    public function test_update_execute_persists_and_reports_before_after(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题', 'quantity' => 1]);

        $user = $this->actor();
        $this->actingAs($user, 'web');

        $result = $this->invokeExecute($update, new McpRequest([
            'id' => $record->getKey(),
            'title' => '新标题',
            'quantity' => 2,
        ]));

        $this->assertSame('旧标题', $result['changed']['title']['before']);
        $this->assertSame('新标题', $result['changed']['title']['after']);
        $this->assertSame(1, $result['changed']['quantity']['before']);
        $this->assertSame(2, $result['changed']['quantity']['after']);

        $fresh = $record->fresh();
        $this->assertSame('新标题', $fresh->title);
        $this->assertSame(2, (int) $fresh->quantity);
        // 未提交的字段保持原值（部分更新）
        $this->assertSame('草稿正文', $fresh->body);
    }

    public function test_update_is_denied_at_record_level_gate(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);

        $user = $this->makeUser();
        $this->grantPolicies();
        // 类级 update 放行（实例尚未持久化），记录级 update 拒绝（记录已存在）。
        Gate::define('update', static fn (TestUser $u, mixed $target = null): bool
            => ! ($target instanceof WritableItem) || ! $target->exists);
        $this->actingAs($user, 'web');

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('无权修改该记录。');

        $this->invokeExecute($update, new McpRequest(['id' => $record->getKey(), 'title' => 'x']));
    }

    public function test_update_optimistic_lock_conflict_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);
        $staleTimestamp = $record->updated_at->toIso8601String();

        // 模拟并发：另一个请求已把记录更新到更晚的时间。
        $record->forceFill(['updated_at' => $record->updated_at->copy()->addMinute()])->saveQuietly();

        $user = $this->actor();
        $this->actingAs($user, 'web');

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('记录已被他人修改，请重新读取后再试。');

        $this->invokeExecute($update, new McpRequest([
            'id' => $record->getKey(),
            'title' => '新标题',
            'expected_updated_at' => $staleTimestamp,
        ]));
    }

    // ---------------------------------------------------------------------
    // 载荷安全：字段白名单 / 敏感 / 关系 / 越界脏字段
    // ---------------------------------------------------------------------

    public function test_payload_rejects_unsafe_relationship_and_unknown_fields(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $user = $this->actor();
        $this->actingAs($user, 'web');

        $cases = [
            ['secret', '字段 [secret] 需在后台表单中修改。'],
            ['category_id', '字段 [category_id] 需在后台表单中修改。'],
            ['attachment', '字段 [attachment] 需在后台表单中修改。'],
            ['not_fillable', '字段 [not_fillable] 需在后台表单中修改。'],
            ['totally_unknown', '字段 [totally_unknown] 不在可写白名单内。'],
        ];

        foreach ($cases as [$field, $expected]) {
            try {
                $this->invokeExecute($create, new McpRequest(['title' => 't', 'status' => 'draft', $field => 'x']));
                $this->fail("字段 {$field} 本应被拒绝，但没有抛异常。");
            } catch (ToolRejection $e) {
                $this->assertSame($expected, $e->getMessage(), "字段 {$field} 的拒绝文案不符。");
            }
        }

        // 全部被拒绝，库里不应有任何记录。
        $this->assertSame(0, WritableItem::query()->count());
    }

    public function test_dirty_field_outside_whitelist_aborts_the_whole_write(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $user = $this->actor();
        $this->actingAs($user, 'web');

        try {
            // 修改器会把 hidden 的 secret 也带进 attributes → 越界脏字段
            $this->invokeExecute($create, new McpRequest([
                'title' => 't',
                'body' => '__escape__',
                'status' => 'draft',
            ]));
            $this->fail('越界脏字段本应整笔回滚，但没有抛异常。');
        } catch (ToolRejection $e) {
            $this->assertSame('字段 [secret] 不在可写白名单内。', $e->getMessage());
        }

        // 整笔回滚：没有写入任何记录。
        $this->assertSame(0, WritableItem::query()->count());
    }

    // ---------------------------------------------------------------------
    // 聊天侧审批文案（describe / preview）
    // ---------------------------------------------------------------------

    public function test_chat_describe_and_preview_describe_the_write(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');
        $update = $this->toolByName($slug.'_update');

        // 聊天侧的审批预览运行在已登录用户上下文：需要认证用户 + 面板 + view/update 权限。
        $user = $this->actor();
        $this->actingAs($user, 'web');

        $createDescription = $create->describe(['title' => '标题A', 'status' => 'draft']);
        $this->assertStringContainsString('新建', $createDescription);
        $this->assertStringContainsString('标题=标题A', $createDescription);

        $record = $this->makeRecord(['title' => '旧标题']);
        $updateDescription = $update->describe(['id' => $record->getKey(), 'title' => '新标题']);
        $this->assertStringContainsString('修改', $updateDescription);
        $this->assertStringContainsString('#'.$record->getKey(), $updateDescription);
        $this->assertStringContainsString('标题=新标题', $updateDescription);

        $preview = $update->preview(['id' => $record->getKey(), 'title' => '新标题']);
        $this->assertNotEmpty($preview);
        $first = $preview[0];
        $this->assertSame('标题', $first['label']);
        $this->assertSame('旧标题', $first['before']);
        $this->assertSame('新标题', $first['after']);
    }

    // ---------------------------------------------------------------------
    // MCP：逐工具授权（require_explicit_scope）
    // ---------------------------------------------------------------------

    public function test_mcp_write_tools_require_explicit_tool_scope(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $createName = $slug.'_create';
        $updateName = $slug.'_update';
        $listName = $slug.'_list';

        $user = $this->actor();

        // 宽令牌（无 tool: 逐工具范围）：写工具一律不列出，只读工具照常。
        $broad = $user->createToken('broad', ['write', 'read'])->plainTextToken;
        $broadNames = $this->mcpToolNames($this->listMcpTools($broad));
        $this->assertContains($listName, $broadNames);
        $this->assertNotContains($createName, $broadNames);
        $this->assertNotContains($updateName, $broadNames);

        // 点名 create 的令牌：只列出 create，不列出 update。
        $scoped = $user->createToken('scoped', ['write', 'read', 'tool:'.$createName])->plainTextToken;
        $scopedNames = $this->mcpToolNames($this->listMcpTools($scoped));
        $this->assertContains($createName, $scopedNames);
        $this->assertNotContains($updateName, $scopedNames);

        // 点名后可实际写入。
        $response = $this->callMcpTool($scoped, $createName, [
            'title' => 'MCP 写入',
            'status' => 'live',
        ]);
        $response->assertOk();
        $payload = json_decode((string) $response->json('result.content.0.text'), true);
        $this->assertIsArray($payload);
        $this->assertSame('MCP 写入', $payload['record']['title']);
        $this->assertSame(1, WritableItem::query()->where('title', 'MCP 写入')->count());
    }

    // ---------------------------------------------------------------------
    // 复审四项必改的回归
    // ---------------------------------------------------------------------

    public function test_writable_set_excludes_disabled_and_non_visible_fields(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create')->toArray();
        $props = $create['inputSchema']['properties'];

        // 可见列 + fillable + 安全组件的字段应可写。
        foreach (['title', 'body', 'quantity', 'is_active', 'status', 'sku'] as $field) {
            $this->assertArrayHasKey($field, $props, "字段 {$field} 本应可写。");
        }

        // disabled 组件（locked）即便可见列 + fillable 也不可写。
        // hidden / 关系 Select / FileUpload / 非 fillable 一律排除。
        foreach (['locked', 'secret', 'category_id', 'attachment', 'not_fillable'] as $field) {
            $this->assertArrayNotHasKey($field, $props, "字段 {$field} 本不应可写。");
        }
    }

    public function test_write_fields_narrowing_limits_writable_set(): void
    {
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields' => ['title']]);
        ResourceToolRegistry::flush();

        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $props = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'];

        $this->assertArrayHasKey('title', $props);
        $this->assertArrayNotHasKey('body', $props);
        $this->assertArrayNotHasKey('quantity', $props);
        $this->assertArrayNotHasKey('status', $props);
        $this->assertArrayNotHasKey('sku', $props);
    }

    public function test_write_fields_include_extends_writable_set_without_visible_column(): void
    {
        // 无 write_fields_include：slug 只在表单上、不在可见列，默认进不了可写白名单。
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $defaultProps = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'];
        $this->assertArrayNotHasKey('slug', $defaultProps, '未显式点名的 slug 不应进白名单。');

        // 显式点名：slug 是模型真实列 + fillable + 安全表单字段，仅因缺表格列而被排除，应被纳入。
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields_include' => ['slug']]);
        ResourceToolRegistry::flush();

        $create = $this->toolByName($slug.'_create');
        $props = $create->toArray()['inputSchema']['properties'];
        $this->assertArrayHasKey('slug', $props);
        // 其余默认可写字段保持不变（可见列门槛的放宽不得外溢）。
        foreach (['title', 'body', 'status'] as $field) {
            $this->assertArrayHasKey($field, $props);
        }

        $this->actingAs($this->actor(), 'web');
        $result = $this->invokeExecute($create, new McpRequest([
            'slug' => 'hello-world',
            'title' => '你好',
            'status' => 'draft',
        ]));
        // 回显 record 只含表格可见列；slug 不在其中，但必须已落库。
        $this->assertSame('你好', $result['record']['title']);
        $this->assertSame('hello-world', WritableItem::query()->findOrFail($result['id'])->slug);
    }

    public function test_write_fields_include_skips_relations_and_non_columns(): void
    {
        // 关联名/不存在的列即使被点名也绝不放行（fail-closed）。
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields_include' => ['not_fillable', 'ghost_column']]);
        ResourceToolRegistry::flush();

        $props = $this->toolByName(
            ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create',
        )->toArray()['inputSchema']['properties'];

        $this->assertArrayNotHasKey('not_fillable', $props);
        $this->assertArrayNotHasKey('ghost_column', $props);
    }

    public function test_write_fields_include_uses_the_resource_query_connection_for_schema(): void
    {
        // 资源查询经 getEloquentQuery() 使用独立连接（与模型默认连接不同），真实列判定必须用该连接。
        // 用临时文件 SQLite，避免 :memory: 在连接重建后变成新空库（表不可见）。
        $file = sys_get_temp_dir().'/cmf-agent-conn-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($file);

        $connection = 'writable_column_check';
        config(['database.connections.'.$connection => [
            'driver' => 'sqlite',
            'database' => $file,
            'prefix' => '',
        ]]);

        Schema::connection($connection)->create('writable_items', function (Blueprint $table): void {
            $table->id();
            // 注意：不建 slug —— 默认连接上才有 slug；写入连接独有的只有 alt_only。
            $table->string('alt_only')->nullable();
        });

        $candidates = ['alt_only', 'slug', 'body.detail', 'display_name', 'category'];
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields_include' => $candidates]);

        // 先在默认连接上取到 create 实例（模拟旧缓存描述/旧授权仍持有该工具），
        // 再切换资源查询连接：发现期不再生成任何写工具，但 schema 的真实列判定仍必须跟随
        // 资源查询连接（getEloquentQuery()），而不是模型默认连接。
        $prefix = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($prefix.'_create');

        WritableTestResource::$queryConnectionOverride = $connection;
        ResourceToolRegistry::flush();

        try {
            $model = new WritableItem();
            $this->assertNotSame($connection, $model->getConnection()->getName(), '模型默认连接必须与资源查询连接不同。');
            $this->assertFalse($model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'alt_only'), '默认连接上不应有 alt_only。');
            $this->assertSame($candidates, array_values(array_intersect($candidates, $model->getFillable())), '候选字段都应在 fillable 里，避免被 fillable 规则提前排除。');

            // 非默认连接资源发现期不生成 create/update，仅保留 list/get。
            $generated = array_map(
                static fn (string $class): string => (new $class)->name(),
                $this->generatedClasses(),
            );
            $this->assertNotContains($prefix.'_create', $generated, '非默认连接资源不得生成 create');
            $this->assertNotContains($prefix.'_update', $generated, '非默认连接资源不得生成 update');

            $safeFields = FormFieldInspector::safeFields(WritableTestResource::class, 'create');
            foreach ($candidates as $field) {
                $this->assertTrue($safeFields[$field]['rules_ok'] ?? false, "{$field} 必须通过表单检查（证明真实列过滤是唯一拦截点）。");
            }

            $properties = (array) $create->toArray()['inputSchema']['properties'];
            // 只有写入连接独有的真实列 alt_only 放行；默认连接独有的 slug 不放行；
            // body.detail（点路径）、display_name（访问器）、category（关联）一律不放行。
            $this->assertSame(['alt_only'], array_values(array_intersect($candidates, array_keys($properties))), 'create');
        } finally {
            WritableTestResource::$queryConnectionOverride = null;
            DB::purge($connection);
            @unlink($file);
        }
    }

    public function test_create_non_constraint_database_error_is_rethrown_not_masked(): void
    {
        // 在独立连接上造一张正常的 writable_items，再让 insert 抛出非约束（HY000 类）数据库错误。
        $file = sys_get_temp_dir().'/cmf-agent-broken-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($file);
        config(['database.connections.writable_broken' => [
            'driver' => 'sqlite',
            'database' => $file,
            'prefix' => '',
        ]]);
        DB::purge('writable_broken');

        Schema::connection('writable_broken')->create('writable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->nullable();
            $table->string('title')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        // 写工具只对默认连接开放：在默认连接上注入非约束错误（非默认连接不再生成 create）。
        try {
            $create = $this->toolByName(ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create');
            $this->actingAs($this->actor(), 'web');

            $thrown = false;
            DB::connection()->listen(static function ($query) use (&$thrown): void {
                if (! $thrown && str_starts_with(strtolower(ltrim($query->sql)), 'insert into')) {
                    $thrown = true;
                    throw new \Illuminate\Database\QueryException(
                        DB::getDefaultConnection(), $query->sql, $query->bindings, new \PDOException('simulated non-constraint failure'),
                    );
                }
            });

            try {
                $this->invokeExecute($create, new McpRequest(['title' => '连接故障', 'status' => 'draft']));
                $this->fail('非约束数据库错误本应原样抛出 QueryException。');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringNotContainsString('数据库约束拒绝写入', $e->getMessage());
            }

            $this->assertTrue($thrown, '测试注入的数据库错误确实发生了。');
        } finally {
            WritableItem::$connectionOverride = null;
            DB::purge('writable_broken');
            @unlink($file);
        }
    }

    public function test_create_missing_required_slug_fails_validation_before_database(): void
    {
        // slug 已进白名单：缺 slug 先被 Validator 的 required 规则拦截，绝不落库触发 NOT NULL 异常。
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields_include' => ['slug']]);
        ResourceToolRegistry::flush();

        $create = $this->toolByName(ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create');
        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($create, new McpRequest(['title' => '缺 slug']));
            $this->fail('缺少 required slug 本应被校验拒绝。');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('slug', $e->errors());
        }

        $this->assertSame(0, WritableItem::query()->count());
    }

    public function test_create_database_constraint_violation_yields_diagnosable_rejection(): void
    {
        // 表单规则放行但 DB 唯一约束拒绝（title 无 unique 规则）：
        // QueryException 必须收敛成可诊断拒绝，而不是冒成「工具执行失败。」。
        Schema::table('writable_items', static function (Blueprint $table): void {
            $table->unique('title');
        });

        $create = $this->toolByName(ResourceToolRegistry::toolNamePrefix(WritableTestResource::class).'_create');
        $this->actingAs($this->actor(), 'web');

        $this->invokeExecute($create, new McpRequest(['title' => '重复标题', 'status' => 'draft']));

        try {
            $this->invokeExecute($create, new McpRequest(['title' => '重复标题', 'status' => 'draft']));
            $this->fail('重复 title 本应触发数据库约束拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('保存失败：数据库约束拒绝写入，请检查必填字段与唯一性约束。', $e->getMessage());
        }

        $this->assertSame(1, WritableItem::query()->count());
    }

    public function test_server_side_type_and_length_are_enforced(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $user = $this->actor();
        $this->actingAs($user, 'web');

        // 类型：quantity 必须是数值。
        try {
            $this->invokeExecute($create, new McpRequest(['title' => 't', 'status' => 'draft', 'quantity' => 'not-an-int']));
            $this->fail('非数值的 quantity 本应校验失败。');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('quantity', $e->errors());
        }

        // 长度：title 超过 255。
        try {
            $this->invokeExecute($create, new McpRequest(['title' => str_repeat('a', 300), 'status' => 'draft']));
            $this->fail('超长 title 本应校验失败。');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('title', $e->errors());
        }

        // 校验失败不落库。
        $this->assertSame(0, WritableItem::query()->count());
    }

    public function test_unique_rule_ignores_current_record_on_update(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $a = $this->makeRecord(['title' => 'A', 'sku' => 'SKU-A']);
        $this->makeRecord(['title' => 'B', 'sku' => 'SKU-B']);

        $user = $this->actor();
        $this->actingAs($user, 'web');

        // 更新记录 A、sku 保持自身值：unique(ignoreRecord) 应忽略当前记录。
        $result = $this->invokeExecute($update, new McpRequest([
            'id' => $a->getKey(),
            'sku' => 'SKU-A',
            'title' => 'A2',
        ]));
        $this->assertSame('SKU-A', $result['record']['sku']);
        $this->assertSame('A2', $a->fresh()->title);

        // 改成被 B 占用的 sku：应校验失败。
        try {
            $this->invokeExecute($update, new McpRequest(['id' => $a->getKey(), 'sku' => 'SKU-B']));
            $this->fail('重复 sku 本应校验失败。');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('sku', $e->errors());
        }
    }

    public function test_preview_hides_old_value_without_view_permission(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);

        $user = $this->actor(view: false);
        $this->actingAs($user, 'web');

        // 无 view 权限：预览不得读取/回显旧值。
        $this->assertSame([], $update->preview(['id' => $record->getKey(), 'title' => '新标题']));
        $this->assertSame('旧标题', $record->fresh()->title);
    }

    public function test_create_response_omits_record_without_view_permission(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $user = $this->actor(view: false);
        $this->actingAs($user, 'web');

        $result = $this->invokeExecute($create, new McpRequest(['title' => '新记录', 'status' => 'draft']));

        // 记录已写库，但无 view 权限时响应不投影详情；顶层 id 仍按可见性规则给出。
        $this->assertSame(1, WritableItem::query()->where('title', '新记录')->count());
        $this->assertIsInt($result['id']);
        $this->assertNull($result['record']);
    }

    public function test_invalid_expected_updated_at_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);

        $user = $this->actor();
        $this->actingAs($user, 'web');

        $this->expectException(ToolRejection::class);
        $this->expectExceptionMessage('并发条件 expected_updated_at 不是合法时间戳。');

        $this->invokeExecute($update, new McpRequest([
            'id' => $record->getKey(),
            'title' => 'x',
            'expected_updated_at' => 'not-a-timestamp',
        ]));
    }

    // ---------------------------------------------------------------------
    // 第三次返修：4 项必改的回归
    // ---------------------------------------------------------------------

    public function test_update_form_resolves_edit_context_disables_edit_only_field(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

        $createProps = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'];
        $updateProps = $this->toolByName($slug.'_update')->toArray()['inputSchema']['properties'];

        // create 走 create 上下文：disabledOn('edit') 未生效 → 可写。
        $this->assertArrayHasKey('edit_locked', $createProps);
        // update 走 Filament 的 'edit' 上下文：disabledOn('edit') 生效 → 排除。
        $this->assertArrayNotHasKey('edit_locked', $updateProps);
    }

    public function test_select_rejects_value_outside_declared_options(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($create, new McpRequest(['title' => 't', 'status' => 'bogus']));
            $this->fail('不在候选项内的 status 本应校验失败。');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame(0, WritableItem::query()->count());
    }

    public function test_unresolvable_select_field_is_excluded_and_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $props = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'];

        // 候选值无法解析的单选字段：fail-closed 排除，不进可写白名单。
        $this->assertArrayNotHasKey('dyn_status', $props);

        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($create = $this->toolByName($slug.'_create'), new McpRequest([
                'title' => 't',
                'status' => 'draft',
                'dyn_status' => 'x',
            ]));
            $this->fail('不可解析候选的单选字段本应被拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('字段 [dyn_status] 需在后台表单中修改。', $e->getMessage());
        }
    }

    public function test_create_response_hidden_by_scoped_query_omits_record(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $this->actingAs($this->actor(), 'web');

        WritableItem::$hideHiddenTitle = true;

        try {
            $result = $this->invokeExecute($create, new McpRequest(['title' => '__hidden__', 'status' => 'draft']));
        } finally {
            WritableItem::$hideHiddenTitle = false;
        }

        // 记录已落库，但资源查询范围内查不到 → 只回写入状态，不回显 record。
        $this->assertSame(1, WritableItem::withoutGlobalScopes()->where('title', '__hidden__')->count());
        $this->assertIsInt($result['id']);
        $this->assertTrue($result['saved']);
        $this->assertArrayNotHasKey('record', $result);
    }

    public function test_update_response_hidden_by_scoped_query_omits_after(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);

        $this->actingAs($this->actor(), 'web');

        WritableItem::$hideHiddenTitle = true;

        try {
            $result = $this->invokeExecute($update, new McpRequest([
                'id' => $record->getKey(),
                'title' => '__hidden__',
            ]));
        } finally {
            WritableItem::$hideHiddenTitle = false;
        }

        // 更新已落库（用无 scope 查询确认），但写后记录不在资源查询范围：
        // 不回显 record，也不泄露 changed.after（仅保留 before / 写入状态）。
        $this->assertSame('__hidden__', WritableItem::withoutGlobalScopes()->find($record->getKey())->title);
        $this->assertTrue($result['saved']);
        $this->assertArrayNotHasKey('record', $result);
        $this->assertArrayHasKey('changed', $result);
        $this->assertArrayHasKey('before', $result['changed']['title']);
        $this->assertArrayNotHasKey('after', $result['changed']['title']);
    }

    public function test_empty_visible_columns_yield_zero_writable_fields(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

        WritableTestResource::$breakTable = true;
        ResourceToolRegistry::flush();

        try {
            $props = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'] ?? [];
        } finally {
            WritableTestResource::$breakTable = false;
            ResourceToolRegistry::flush();
        }

        // 可见列无法初始化 → 零可写字段（绝不退回全量字段）。
        $this->assertCount(0, (array) $props);
    }

    public function test_non_default_connection_update_is_rejected_even_when_tool_cached(): void
    {
        $file = sys_get_temp_dir().'/cmf-agent-alt-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($file);
        config(['database.connections.writable_alt' => [
            'driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('writable_alt');
        Schema::connection('writable_alt')->create('writable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->integer('quantity')->nullable();
            $table->boolean('is_active')->nullable();
            $table->string('secret')->nullable();
            $table->string('status')->nullable();
            $table->string('opt_status')->nullable();
            $table->string('sku')->nullable();
            $table->string('locked')->nullable();
            $table->string('edit_locked')->nullable();
            $table->string('dyn_status')->nullable();
            $table->timestamps();
        });

        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        // 先在默认连接下取得（模拟缓存/旧授权里的）update 工具实例。
        $update = $this->toolByName($slug.'_update');

        WritableItem::$connectionOverride = 'writable_alt';

        try {
            $record = WritableItem::query()->create(['slug' => 'old-alt', 'title' => '旧', 'status' => 'draft']);
            $this->assertSame('writable_alt', $record->getConnectionName());
            $this->actingAs($this->actor(), 'web');

            try {
                $this->invokeExecute($update, new McpRequest(['id' => $record->getKey(), 'title' => '新']));
                $this->fail('非默认连接资源的 update 必须 fail closed。');
            } catch (ToolRejection $e) {
                $this->assertStringContainsString('不在默认数据库连接', $e->getMessage());
            }

            $this->assertSame('旧', DB::connection('writable_alt')->table('writable_items')->where('id', $record->getKey())->value('title'));
        } finally {
            WritableItem::$connectionOverride = null;
            DB::purge('writable_alt');
            @unlink($file);
        }
    }

    public function test_expected_updated_at_non_string_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);
        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($update, new McpRequest([
                'id' => $record->getKey(),
                'title' => 'x',
                'expected_updated_at' => ['2025-01-01T00:00:00+00:00'],
            ]));
            $this->fail('数组形式的 expected_updated_at 本应被拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('并发条件 expected_updated_at 必须是合法的 ISO 8601 时间戳。', $e->getMessage());
        }

        // 非 ISO 的字符串同样拒绝。
        try {
            $this->invokeExecute($update, new McpRequest([
                'id' => $record->getKey(),
                'title' => 'x',
                'expected_updated_at' => 'tomorrow',
            ]));
            $this->fail('非 ISO 的 expected_updated_at 本应被拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('并发条件 expected_updated_at 不是合法时间戳。', $e->getMessage());
        }
    }

    public function test_oversized_numeric_id_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);
        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($update, new McpRequest([
                'id' => '999999999999999999999999',
                'title' => 'x',
            ]));
            $this->fail('超出 int 范围的纯数字主键字符串本应被拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('参数 id 必须是正整数。', $e->getMessage());
        }

        $this->assertSame('旧标题', WritableItem::query()->find($record->getKey())->title);
    }

    // ---------------------------------------------------------------------
    // 第四次返修：3 项边界正确性回归
    // ---------------------------------------------------------------------

    public function test_update_after_hidden_when_view_revoked_by_post_write_state(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);

        $user = $this->actor();
        // 更新前记录可见；更新后标题变为 '__deny__' 时，Policy 拒绝查看。
        Gate::define('view', static fn (TestUser $u, mixed $target = null): bool
            => ! ($target instanceof WritableItem && $target->title === '__deny__'));
        $this->actingAs($user, 'web');

        $result = $this->invokeExecute($update, new McpRequest([
            'id' => $record->getKey(),
            'title' => '__deny__',
        ]));

        // 更新已落库（记录仍在资源查询范围内）。
        $this->assertSame('__deny__', WritableItem::query()->find($record->getKey())->title);
        // 写后 view 被拒：不回显 record，也不泄露 changed.after（仅保留 before）。
        $this->assertNull($result['record']);
        $this->assertArrayHasKey('changed', $result);
        $this->assertArrayHasKey('before', $result['changed']['title']);
        $this->assertArrayNotHasKey('after', $result['changed']['title']);
    }

    public function test_optional_select_blank_value_is_normalized_to_null(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $this->actingAs($this->actor(), 'web');

        foreach (['', '   '] as $blank) {
            $result = $this->invokeExecute($create, new McpRequest([
                'title' => '空白单选',
                'status' => 'draft',
                'opt_status' => $blank,
            ]));

            $row = WritableItem::query()->findOrFail($result['id']);
            // 可选单选空白串/纯空白按契约归一为 null，不落库为空白、也不报错。
            $this->assertNull($row->opt_status);
        }
    }

    public function test_required_select_blank_value_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $this->actingAs($this->actor(), 'web');

        try {
            $this->invokeExecute($create, new McpRequest([
                'title' => '必填单选空白',
                'status' => '   ',
            ]));
            $this->fail('必填单选空白值本应被拒绝。');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $this->assertSame(0, WritableItem::query()->count());
    }

    public function test_expected_updated_at_blank_or_nonexistent_date_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');

        $record = $this->makeRecord(['title' => '旧标题']);
        $this->actingAs($this->actor(), 'web');

        // 空串 / 纯空白：绝不退化成“无并发条件”，直接拒绝。
        foreach (['', '   '] as $blank) {
            try {
                $this->invokeExecute($update, new McpRequest([
                    'id' => $record->getKey(),
                    'title' => 'x',
                    'expected_updated_at' => $blank,
                ]));
                $this->fail('空白 expected_updated_at 本应被拒绝。');
            } catch (ToolRejection $e) {
                $this->assertSame('并发条件 expected_updated_at 必须是合法的 ISO 8601 时间戳。', $e->getMessage());
            }
        }

        // 形状合法但日历不存在的日期（PHP 会归一化成 3 月 2 日）必须拒绝。
        try {
            $this->invokeExecute($update, new McpRequest([
                'id' => $record->getKey(),
                'title' => 'x',
                'expected_updated_at' => '2026-02-30T12:00:00Z',
            ]));
            $this->fail('不存在的日期本应被拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('并发条件 expected_updated_at 不是合法时间戳。', $e->getMessage());
        }

        // 记录未被修改。
        $this->assertSame('旧标题', WritableItem::query()->find($record->getKey())->title);
    }

    // ---------------------------------------------------------------------
    // 第五次返修：验收 3 项正确性回归
    // ---------------------------------------------------------------------

    public function test_same_second_updates_with_same_expected_version_conflict(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');
        $get = $this->toolByName($slug.'_get');

        // 固定时钟到同一秒：两次写入都发生在 2026-12-03T09:40:00Z。
        Carbon::setTestNow(Carbon::parse('2026-12-03T09:40:00Z'));

        try {
            $record = $this->makeRecord(['title' => '初始']);
            $this->actingAs($this->actor(), 'web');

            // makeRecord 直接写库（未经写工具），并发版本初始为 0。
            $version = $this->invokeExecute($get, new McpRequest(['id' => $record->getKey()]))['version'];
            $this->assertSame(0, $version);

            // 第一次：用当前版本作为并发令牌，成功落库 first。
            $first = $this->invokeExecute($update, new McpRequest([
                'id' => $record->getKey(),
                'title' => 'first change',
                'expected_version' => $version,
            ]));

            $this->assertSame('first change', WritableItem::query()->find($record->getKey())->title);
            // 版本严格 +1；updated_at 保持真实时间（固定时钟下即 09:40:00），绝不写入未来。
            $this->assertSame($version + 1, $first['version']);
            $this->assertSame('2026-12-03T09:40:00+00:00', WritableItem::query()->find($record->getKey())->updated_at->toIso8601String());

            // 第二次：同一秒内、仍用同一个（已过期的）版本 → 必须冲突拒绝，不得覆盖。
            try {
                $this->invokeExecute($update, new McpRequest([
                    'id' => $record->getKey(),
                    'title' => 'second change',
                    'expected_version' => $version,
                ]));
                $this->fail('同一秒内用旧版本令牌重复更新，本应冲突拒绝。');
            } catch (ToolRejection $e) {
                $this->assertSame('记录已被他人修改，请重新读取后再试。', $e->getMessage());
            }

            $this->assertSame('first change', WritableItem::query()->find($record->getKey())->title);
            $this->assertSame($version + 1, $this->invokeExecute($get, new McpRequest(['id' => $record->getKey()]))['version']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_consecutive_updates_keep_updated_at_real_and_version_increments(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');
        $get = $this->toolByName($slug.'_get');

        Carbon::setTestNow(Carbon::parse('2026-12-03T09:40:00Z'));

        try {
            $record = $this->makeRecord(['title' => 'c0']);
            $this->actingAs($this->actor(), 'web');

            $version = 0; // makeRecord 直接写库，版本从 0 起

            for ($i = 1; $i <= 3; $i++) {
                $result = $this->invokeExecute($update, new McpRequest([
                    'id' => $record->getKey(),
                    'title' => 'c'.$i,
                    'expected_version' => $version,
                ]));

                $version++;
                $this->assertSame($version, $result['version']);

                $row = WritableItem::query()->find($record->getKey());
                // updated_at 始终等于真实应用时钟（固定 09:40:00），不写入未来、不随连续写入漂移。
                $this->assertSame('2026-12-03T09:40:00+00:00', $row->updated_at->toIso8601String());
                $this->assertLessThanOrEqual(Carbon::now()->timestamp, $row->updated_at->timestamp);
            }

            // 应用时钟前进到 09:40:05 后再更新：updated_at 跟随真实时间，版本继续 +1。
            Carbon::setTestNow(Carbon::parse('2026-12-03T09:40:05Z'));

            $result = $this->invokeExecute($update, new McpRequest([
                'id' => $record->getKey(),
                'title' => 'c-late',
                'expected_version' => $version,
            ]));

            $this->assertSame($version + 1, $result['version']);
            $this->assertSame('2026-12-03T09:40:05+00:00', WritableItem::query()->find($record->getKey())->updated_at->toIso8601String());
            $this->assertSame($version + 1, $this->invokeExecute($get, new McpRequest(['id' => $record->getKey()]))['version']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_update_with_only_id_is_noop_and_does_not_touch_version_or_updated_at(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $update = $this->toolByName($slug.'_update');
        $get = $this->toolByName($slug.'_get');

        $record = $this->makeRecord(['title' => '保持']);

        $beforeUpdatedAt = WritableItem::query()->find($record->getKey())->updated_at->toIso8601String();

        $this->actingAs($this->actor(), 'web');

        // 仅传 id（外加匹配的版本）：视为无字段变更 → 不保存、不推进版本、不改 updated_at。
        $result = $this->invokeExecute($update, new McpRequest([
            'id' => $record->getKey(),
            'expected_version' => 0,
        ]));

        $this->assertSame([], $result['changed']);
        $this->assertSame(0, $result['version']);

        $after = WritableItem::query()->find($record->getKey());
        $this->assertSame('保持', $after->title);
        $this->assertSame($beforeUpdatedAt, $after->updated_at->toIso8601String());
        $this->assertSame(0, $this->invokeExecute($get, new McpRequest(['id' => $record->getKey()]))['version']);
    }

    public function test_optional_numeric_blank_values_do_not_store_text_or_echo_wrong_value(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');

        $this->actingAs($this->actor(), 'web');

        foreach (['', '   '] as $blank) {
            $result = $this->invokeExecute($create, new McpRequest([
                'title' => '数值空白',
                'status' => 'draft',
                'quantity' => $blank,
            ]));

            $row = WritableItem::query()->findOrFail($result['id']);

            // 非文本字段空白按可空契约归一为 null：数据库不得存空白文本，也不得回显成 0。
            $this->assertNull($row->getRawOriginal('quantity'));
            $this->assertNull($row->quantity);
            $this->assertNull($result['record']['quantity'] ?? null);
        }
    }

    public function test_empty_fillable_is_fail_closed_without_explicit_write_fields(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

        WritableItem::$emptyFillable = true;
        ResourceToolRegistry::flush();

        try {
            // 空白名单（getFillable() === []，$guarded = []）：schema 不暴露任何可写字段。
            $props = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'] ?? [];
            $this->assertCount(0, (array) $props);

            $this->actingAs($this->actor(), 'web');

            // create 提交任何表单字段都被拒绝（fail-closed，绝不因 isFillable 放宽而落库）。
            try {
                $this->invokeExecute($this->toolByName($slug.'_create'), new McpRequest([
                    'title' => '应被拒绝',
                    'status' => 'draft',
                ]));
                $this->fail('空白名单下 create 本应被拒绝。');
            } catch (ToolRejection $e) {
                $this->assertSame('字段 [title] 需在后台表单中修改。', $e->getMessage());
            }

            // 空载荷 {} 也不得凭空创建空记录（acceptance 复验：零可写字段下 {} 曾被创建）。
            try {
                $this->invokeExecute($this->toolByName($slug.'_create'), new McpRequest([]));
                $this->fail('空白名单下空载荷 create 本应被拒绝。');
            } catch (ToolRejection $e) {
                $this->assertSame('该资源没有可写字段，无法创建。', $e->getMessage());
            }

            $this->assertSame(0, WritableItem::query()->count());
        } finally {
            WritableItem::$emptyFillable = false;
            ResourceToolRegistry::flush();
        }
    }

    public function test_empty_fillable_with_write_fields_allows_only_whitelist(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

        WritableItem::$emptyFillable = true;
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields' => ['title']]);
        ResourceToolRegistry::flush();

        try {
            $props = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'] ?? [];
            $this->assertArrayHasKey('title', $props);
            foreach (['body', 'quantity', 'status', 'sku', 'is_active'] as $field) {
                $this->assertArrayNotHasKey($field, $props, "空白名单下非白名单字段 {$field} 不应可写。");
            }

            $this->actingAs($this->actor(), 'web');

            // 白名单内字段可写。
            $result = $this->invokeExecute($this->toolByName($slug.'_create'), new McpRequest([
                'title' => '白名单写入',
            ]));
            $this->assertSame('白名单写入', WritableItem::query()->findOrFail($result['id'])->title);

            // 白名单外字段一律拒绝（即使 $guarded = [] 让 isFillable 为真）。
            try {
                $this->invokeExecute($this->toolByName($slug.'_create'), new McpRequest([
                    'title' => 'x',
                    'status' => 'draft',
                ]));
                $this->fail('空白名单下白名单外字段本应被拒绝。');
            } catch (ToolRejection $e) {
                $this->assertSame('字段 [status] 需在后台表单中修改。', $e->getMessage());
            }
        } finally {
            WritableItem::$emptyFillable = false;
            ResourceToolRegistry::flush();
        }
    }

    // ---------------------------------------------------------------------
    // 助手
    // ---------------------------------------------------------------------

    // ---------------------------------------------------------------------
    // 第七次返修：一致性快照 / 版本字段回退 / 双条件校验 / 单一表名 / 诊断错误
    // ---------------------------------------------------------------------

    public function test_list_and_get_return_version_zero_for_untracked_records(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $record = $this->makeRecord(['title' => '无版本记录']);

        $this->actingAs($this->actor(), 'web');

        // 该记录未经写工具创建，版本表无对应行：list 与 get 都必须回退 version=0 且字段存在。
        $listed = $this->invokeExecute($this->toolByName($slug.'_list'), new McpRequest([]));
        $this->assertArrayHasKey('version', $listed['records'][0]);
        $this->assertSame(0, $listed['records'][0]['version']);

        $fetched = $this->invokeExecute($this->toolByName($slug.'_get'), new McpRequest(['id' => $record->getKey()]));
        $this->assertSame(0, $fetched['version']);
    }

    public function test_get_reads_record_and_version_in_the_same_sql(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $record = $this->makeRecord(['title' => '快照']);

        $this->actingAs($this->actor(), 'web');

        $observed = [];
        DB::listen(function ($query) use (&$observed): void {
            if (str_contains($query->sql, \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE)) {
                $observed[] = ['connection' => $query->connectionName, 'sql' => $query->sql];
            }
        });

        $payload = $this->invokeExecute($this->toolByName($slug.'_get'), new McpRequest(['id' => $record->getKey()]));

        $this->assertArrayHasKey('version', $payload);
        // 版本必须以“相关子查询”并入记录查询的同一条 SQL，绝不再单独发一次版本查询（否则可跨连接/跨快照）。
        $this->assertCount(1, $observed, 'get 的版本必须并入记录查询的同一条 SQL');
        $this->assertStringContainsString('from "writable_items"', $observed[0]['sql']);
        $this->assertStringContainsString('cmf_agent_write_versions', $observed[0]['sql']);
    }

    public function test_list_reads_records_and_versions_in_the_same_sql(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $this->makeRecord(['title' => '快照A']);
        $this->makeRecord(['title' => '快照B']);

        $this->actingAs($this->actor(), 'web');

        $observed = [];
        DB::listen(function ($query) use (&$observed): void {
            if (str_contains($query->sql, \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE)) {
                $observed[] = ['connection' => $query->connectionName, 'sql' => $query->sql];
            }
        });

        $payload = $this->invokeExecute($this->toolByName($slug.'_list'), new McpRequest([]));

        foreach ($payload['records'] as $row) {
            $this->assertArrayHasKey('version', $row);
        }
        // 当页记录的版本必须并入同一条记录查询 SQL，不得单独发版本查询（避免跨语句/跨连接两次读）。
        $this->assertCount(1, $observed, 'list 的版本必须并入当页记录查询的同一条 SQL');
        $this->assertStringContainsString('writable_items', $observed[0]['sql']);
    }

    public function test_update_rejects_when_both_conditions_given_and_timestamp_stale(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');
        $update = $this->toolByName($slug.'_update');

        $this->actingAs($this->actor(), 'web');

        $created = $this->invokeExecute($create, new McpRequest(['title' => '旧', 'status' => 'draft']));
        $id = $created['id'];
        $version = $created['version'];

        $record = WritableItem::query()->findOrFail($id);
        $staleTimestamp = $record->updated_at->toIso8601String();

        // 模拟并发：只推进真实 updated_at（版本不变），使时间戳过期。
        $record->forceFill(['updated_at' => $record->updated_at->copy()->addMinute()])->saveQuietly();

        // 正确整数版本 + 过期时间戳：两个条件都必须校验，时间戳不通过 → 必须拒绝（不得因版本通过而忽略时间）。
        try {
            $this->invokeExecute($update, new McpRequest([
                'id' => $id,
                'title' => '新',
                'expected_version' => $version,
                'expected_updated_at' => $staleTimestamp,
            ]));
            $this->fail('版本正确但时间戳过期时本应拒绝。');
        } catch (ToolRejection $e) {
            $this->assertSame('记录已被他人修改，请重新读取后再试。', $e->getMessage());
        }

        $this->assertSame('旧', WritableItem::query()->find($id)->title);
    }

    public function test_update_succeeds_when_both_conditions_match(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');
        $update = $this->toolByName($slug.'_update');

        $this->actingAs($this->actor(), 'web');

        $created = $this->invokeExecute($create, new McpRequest(['title' => '旧', 'status' => 'draft']));
        $id = $created['id'];
        $version = $created['version'];
        $goodTimestamp = WritableItem::query()->findOrFail($id)->updated_at->toIso8601String();

        $result = $this->invokeExecute($update, new McpRequest([
            'id' => $id,
            'title' => '新',
            'expected_version' => $version,
            'expected_updated_at' => $goodTimestamp,
        ]));

        $this->assertSame('新', $result['changed']['title']['after']);
        $this->assertSame($version + 1, $result['version']);
        $this->assertSame('新', WritableItem::query()->find($id)->title);
    }

    public function test_update_with_only_version_still_passes(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create');
        $update = $this->toolByName($slug.'_update');

        $this->actingAs($this->actor(), 'web');

        $created = $this->invokeExecute($create, new McpRequest(['title' => '旧', 'status' => 'draft']));
        $version = $created['version'];

        $result = $this->invokeExecute($update, new McpRequest([
            'id' => $created['id'],
            'title' => '新',
            'expected_version' => $version,
        ]));

        $this->assertSame('新', $result['changed']['title']['after']);
        $this->assertSame($version + 1, $result['version']);
    }

    public function test_write_version_table_name_has_single_source(): void
    {
        // 表名单一来源：常量即迁移建的表，且不再有可配置版本表名。
        $this->assertSame('cmf_agent_write_versions', \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE);
        $this->assertTrue(Schema::hasTable(\Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE));
        $this->assertNull(config('cmf-agent.resource_tools.write_tools.version_table'));
    }

    public function test_missing_version_table_fails_with_diagnosable_error(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $table = \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE;

        $record = $this->makeRecord(['title' => '诊断']);
        $this->actingAs($this->actor(), 'web');

        Schema::dropIfExists($table);

        try {
            try {
                $this->invokeExecute($this->toolByName($slug.'_get'), new McpRequest(['id' => $record->getKey()]));
                $this->fail('版本表缺失时应 fail-closed 明确报错。');
            } catch (ToolRejection $e) {
                $this->assertStringContainsString('并发版本存储不可用', $e->getMessage());
                $this->assertNotSame('工具执行失败。', $e->getMessage());
            }
        } finally {
            if (! Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $tbl): void {
                    $tbl->id();
                    $tbl->string('resource', 191);
                    $tbl->string('record_key', 191);
                    $tbl->unsignedBigInteger('version')->default(0);
                    $tbl->unique(['resource', 'record_key']);
                });
            }
        }
    }

    // ---------------------------------------------------------------------
    // 第七次返修：真实 /mcp 交错回归（一致性快照 + 拒绝过期令牌覆盖）
    // ---------------------------------------------------------------------

    public function test_mcp_list_and_get_agree_on_version_zero_for_untracked_record(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $this->makeRecord(['title' => 'MCP无版本']);

        $user = $this->actor();
        $token = $user->createToken('ro', ['read'])->plainTextToken;

        // 旧记录（无版本行）经真实 /mcp：list 与 get 都必须输出 version=0，不得缺字段。
        $listResp = $this->callMcpTool($token, $slug.'_list', []);
        $listResp->assertOk();
        $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
        $this->assertIsArray($listPayload);
        $row = collect($listPayload['records'])->firstWhere('title', 'MCP无版本');
        $this->assertNotNull($row, 'list 未返回目标记录');
        $this->assertArrayHasKey('version', $row);
        $this->assertSame(0, $row['version']);

        $getResp = $this->callMcpTool($token, $slug.'_get', ['id' => $row['id']]);
        $getResp->assertOk();
        $getPayload = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($getPayload);
        $this->assertSame(0, $getPayload['version']);
    }

    public function test_mcp_get_returns_consistent_snapshot_and_stale_version_update_is_rejected(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $createName = $slug.'_create';
        $updateName = $slug.'_update';

        $user = $this->actor();
        $token = $user->createToken('rw', ['write', 'read', 'tool:'.$createName, 'tool:'.$updateName, 'tool:'.$slug.'_get'])->plainTextToken;

        $createResp = $this->callMcpTool($token, $createName, ['title' => 'A', 'status' => 'draft']);
        $createResp->assertOk();
        $created = json_decode((string) $createResp->json('result.content.0.text'), true);
        $this->assertIsArray($created);
        $id = (int) $created['id'];
        $v1 = (int) $created['version'];
        $this->assertSame(1, $v1);

        // 模拟第二连接已提交：直接改标题为 B 并把版本推进到 v1+1。
        DB::transaction(function () use ($id, $v1): void {
            WritableItem::query()->whereKey($id)->update(['title' => 'B']);
            DB::table(\Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE)
                ->where('resource', WritableItem::class)
                ->where('record_key', (string) $id)
                ->update(['version' => $v1 + 1]);
        });

        // 真实 /mcp get：record 与 version 必须同属一个提交（B / v1+1），不能是旧记录 A + 新版本。
        $getResp = $this->callMcpTool($token, $slug.'_get', ['id' => $id]);
        $getResp->assertOk();
        $got = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($got);
        $this->assertSame('B', $got['record']['title']);
        $this->assertSame($v1 + 1, $got['version']);

        // 用过期版本 v1 通过 /mcp 尝试覆盖 → 必须拒绝，且第二连接提交的 B 不被覆盖。
        $staleResp = $this->callMcpTool($token, $updateName, ['id' => $id, 'title' => 'C', 'expected_snapshot' => $got['snapshot'], 'expected_version' => $v1]);
        $staleResp->assertOk();
        $staleText = (string) $staleResp->json('result.content.0.text');
        $this->assertStringContainsString('记录已被他人修改', $staleText);
        $this->assertSame('B', WritableItem::query()->find($id)->title);
    }

    public function test_non_default_connection_resource_is_read_only_and_never_touches_version_table(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';

        $file = tempnam(sys_get_temp_dir(), 'cmf-wal-');
        $this->assertNotFalse($file);

        config([
            'database.connections.writable_wal_ro' => [
                'driver' => 'sqlite', 'database' => $file, 'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.connections.writable_wal_default' => [
                'driver' => 'sqlite', 'database' => $file, 'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);
        DB::purge('writable_wal_ro');
        DB::purge('writable_wal_default');
        DB::connection('writable_wal_default')->statement('PRAGMA journal_mode=WAL');

        Schema::connection('writable_wal_default')->create('writable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->integer('quantity')->nullable();
            $table->boolean('is_active')->nullable();
            $table->string('secret')->nullable();
            $table->string('status')->nullable();
            $table->string('opt_status')->nullable();
            $table->string('sku')->nullable();
            $table->string('locked')->nullable();
            $table->string('edit_locked')->nullable();
            $table->string('dyn_status')->nullable();
            $table->timestamps();
        });
        // 故意建好版本表并塞入版本行：只读非默认资源也绝不应访问它。
        Schema::connection('writable_wal_default')->create(\Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->string('resource', 191);
            $table->string('record_key', 191);
            $table->unsignedBigInteger('version')->default(0);
            $table->unique(['resource', 'record_key']);
        });

        $user = $this->actor();
        $token = $user->createToken('wal', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        $id = DB::connection('writable_wal_default')->table('writable_items')->insertGetId([
            'title' => 'writer-race-list', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('writable_wal_default')->table(\Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE)->insert([
            'resource' => WritableItem::class, 'record_key' => (string) $id, 'version' => 5,
        ]);

        WritableTestResource::$queryConnectionOverride = 'writable_wal_ro';
        WritableItem::$connectionOverride = 'writable_wal_default';

        try {
            $observed = [];
            DB::listen(function ($query) use (&$observed): void {
                $observed[] = ['connection' => $query->connectionName, 'sql' => $query->sql];
            });

            $listResp = $this->callMcpTool($token, $listName, []);
            $listResp->assertOk();
            $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
            $this->assertIsArray($listPayload);
            $row = collect($listPayload['records'])->firstWhere('id', $id);
            $this->assertNotNull($row, 'list 未返回目标记录');
            $this->assertSame('writer-race-list', $row['title']);
            $this->assertArrayNotHasKey('version', $row, '非默认连接只读资源不得输出 version');
            $this->assertArrayNotHasKey('snapshot', $row, '非默认连接只读资源不得输出 snapshot');

            $getResp = $this->callMcpTool($token, $getName, ['id' => $id]);
            $getResp->assertOk();
            $got = json_decode((string) $getResp->json('result.content.0.text'), true);
            $this->assertIsArray($got);
            $this->assertArrayNotHasKey('version', $got, '非默认连接只读 get 不得输出 version');
            $this->assertArrayNotHasKey('snapshot', $got);

            $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
            $this->assertContains($listName, $names);
            $this->assertContains($getName, $names);
            $this->assertNotContains($slug.'_update', $names, '非默认连接资源发现期不得生成 update');

            $versionSql = array_values(array_filter(
                $observed,
                static fn (array $o): bool => str_contains($o['sql'], \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE),
            ));
            $this->assertCount(0, $versionSql, '只读非默认资源在任何 list/get 路径都不得访问版本表');
        } finally {
            WritableTestResource::$queryConnectionOverride = null;
            WritableItem::$connectionOverride = null;
            DB::purge('writable_wal_ro');
            DB::purge('writable_wal_default');
            @unlink($file);
        }
    }

    /**
     * W35：非默认连接资源只读——发现期不生成 create/update，旧缓存/旧授权的写工具在执行入口
     * fail closed，业务表零写入且从不访问版本表；同一上下文的默认连接资源不受影响。
     *
     * 复现口径与外部终审一致：只按包内生产迁移部署（版本表只在默认连接），
     * 非默认连接只有业务表，因此旧行为会在 create 后 verifyAndBump() 处报“并发版本存储不可用”。
     */
    public function test_non_default_connection_resource_generates_no_write_tools_and_forced_writes_never_touch_version_table(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'cmf-w35-');
        $this->assertNotFalse($file);

        config(['database.connections.w35_alt' => [
            'driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        DB::purge('w35_alt');

        // 只执行包内生产迁移：默认连接有版本表；非默认连接没有（也不建）。
        $this->assertTrue(Schema::hasTable(WriteVersionStore::TABLE), '默认连接必须已迁移版本表');
        $this->assertFalse(Schema::connection('w35_alt')->hasTable(WriteVersionStore::TABLE), '非默认连接不应有版本表');

        Schema::connection('w35_alt')->create('writable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->nullable();
            $table->string('title')->nullable();
            $table->text('body')->nullable();
            $table->integer('quantity')->nullable();
            $table->boolean('is_active')->nullable();
            $table->string('secret')->nullable();
            $table->string('status')->nullable();
            $table->string('opt_status')->nullable();
            $table->string('sku')->nullable();
            $table->string('locked')->nullable();
            $table->string('edit_locked')->nullable();
            $table->string('dyn_status')->nullable();
            $table->timestamps();
        });
        Schema::create('default_writable_items', function (Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        // 混合配置：非默认连接资源（WritableTestResource）与默认连接资源（DefaultWritableTestResource）
        // 同时开放四类工具，证明隔离不误伤默认资源。
        config(['cmf-agent.resource_tools.resources' => [
            WritableTestResource::class => ['tools' => ['list', 'get', 'create', 'update'], 'per_page' => 5, 'per_page_max' => 10],
            DefaultWritableTestResource::class => ['tools' => ['list', 'get', 'create', 'update'], 'per_page' => 5, 'per_page_max' => 10],
        ]]);

        $panel = Filament::getCurrentPanel() ?? Filament::getPanel((string) config('cmf-agent.panel', 'admin'));
        $this->assertNotNull($panel, '必须能取到 Filament 面板');
        $originalResources = $panel->getResources();
        $panel->resources([WritableTestResource::class, DefaultWritableTestResource::class]);

        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $defaultSlug = ResourceToolRegistry::toolNamePrefix(DefaultWritableTestResource::class);

        // 先在默认连接上生成写工具实例（模拟“旧缓存描述 / 旧授权”仍持有的 create/update）。
        $cachedCreate = $this->toolByName($slug.'_create');
        $cachedUpdate = $this->toolByName($slug.'_update');

        WritableTestResource::$queryConnectionOverride = 'w35_alt';
        WritableItem::$connectionOverride = 'w35_alt';
        ResourceToolRegistry::flush();
        // 面板 boot 阶段已完成，重设工具清单以反映刚覆盖的面板资源交集。
        Agents::useTools(AgentPlugin::toolClasses($panel));

        $observed = [];
        DB::listen(function ($query) use (&$observed): void {
            $observed[] = ['connection' => $query->connectionName, 'sql' => $query->sql];
        });

        try {
            $user = $this->actor();
            $token = $user->createToken('w35', array_merge(['read', 'write'], array_map(
                static fn (string $name): string => 'tool:'.$name,
                [
                    $slug.'_list', $slug.'_get', $slug.'_create', $slug.'_update',
                    $defaultSlug.'_list', $defaultSlug.'_get', $defaultSlug.'_create', $defaultSlug.'_update',
                ],
            )))->plainTextToken;

            // 1) 发现期：非默认连接只有 list/get；默认连接四类工具都在。
            $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
            $this->assertContains($slug.'_list', $names);
            $this->assertContains($slug.'_get', $names);
            $this->assertNotContains($slug.'_create', $names, '非默认连接资源发现期不得生成 create');
            $this->assertNotContains($slug.'_update', $names, '非默认连接资源发现期不得生成 update');

            foreach (['_list', '_get', '_create', '_update'] as $suffix) {
                $this->assertContains($defaultSlug.$suffix, $names, '默认连接资源不得被隔离误伤：'.$suffix);
            }

            // 2) 真实 /mcp 直接 call 未生成的写工具名（含旧令牌/伪造名）：必须拒绝，
            //    且错误信息不得是版本表缺失（证明没走到 verifyAndBump）。
            foreach ([$slug.'_create', $slug.'_update'] as $forged) {
                $response = $this->callMcpTool($token, $forged, ['title' => 'forged', 'status' => 'draft']);
                $this->assertContains($response->getStatusCode(), [400, 200], '未生成的写工具必须被拒绝：'.$forged);
                $rejected = $response->getStatusCode() === 400
                    || (bool) $response->json('result.isError')
                    || $response->json('error') !== null;
                $this->assertTrue($rejected, '未生成的写工具必须被拒绝：'.$forged);

                $body = json_encode($response->json(), JSON_UNESCAPED_UNICODE) ?: '';
                $this->assertStringNotContainsString('并发版本存储不可用', $body, '不得暴露版本表缺失错误：'.$forged);
            }

            // 3) 旧缓存/旧授权持有的写工具实例：预览不声称可写，执行入口 fail closed。
            $this->actingAs($user, 'web');
            $this->assertSame([], $cachedCreate->preview(['title' => 'x']));
            $this->assertSame([], $cachedUpdate->preview(['id' => 1, 'title' => 'x']));

            foreach ([
                [$cachedCreate, ['title' => 'cached', 'status' => 'draft']],
                [$cachedUpdate, ['id' => 1, 'title' => 'cached']],
            ] as [$tool, $arguments]) {
                try {
                    $this->invokeExecute($tool, new McpRequest($arguments));
                    $this->fail('非默认连接资源的写工具必须 fail closed。');
                } catch (ToolRejection $e) {
                    $this->assertStringContainsString('不在默认数据库连接', $e->getMessage());
                }
            }

            // 4) 业务表零行：任何写尝试都没有落库；非默认连接从未访问版本表。
            $this->assertSame(0, DB::connection('w35_alt')->table('writable_items')->count(), '非默认连接业务表必须零行');
            $this->assertSame([], $this->versionTableQueriesOn($observed, 'w35_alt'), '非默认连接的写尝试不得访问版本表');

            // 5) 非默认连接 list/get 正常，且不依赖版本表。
            DB::connection('w35_alt')->table('writable_items')->insert([
                'title' => 'alt-row', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $altId = (int) DB::connection('w35_alt')->table('writable_items')->value('id');

            $listPayload = json_decode((string) $this->callMcpTool($token, $slug.'_list', [])->assertOk()->json('result.content.0.text'), true);
            $this->assertIsArray($listPayload);
            $this->assertNotEmpty($listPayload['records'], '非默认连接 list 必须可用');
            $this->assertArrayNotHasKey('version', $listPayload['records'][0], '非默认连接 list 不得输出 version');
            $this->assertArrayNotHasKey('snapshot', $listPayload['records'][0]);

            $getPayload = json_decode((string) $this->callMcpTool($token, $slug.'_get', ['id' => $altId])->assertOk()->json('result.content.0.text'), true);
            $this->assertIsArray($getPayload);
            $this->assertSame('alt-row', $getPayload['record']['title']);
            $this->assertArrayNotHasKey('version', $getPayload);
            $this->assertArrayNotHasKey('snapshot', $getPayload);
            $this->assertSame([], $this->versionTableQueriesOn($observed, 'w35_alt'), '非默认连接 list/get 不得访问版本表');

            // 6) 同一上下文里的默认连接资源仍可写，并正常推进版本（0 → 1）。
            $createResponse = $this->callMcpTool($token, $defaultSlug.'_create', ['title' => 'default-row', 'status' => 'draft'])->assertOk();
            $this->assertFalse((bool) $createResponse->json('result.isError'), json_encode($createResponse->json(), JSON_UNESCAPED_UNICODE) ?: '');
            $createPayload = json_decode((string) $createResponse->json('result.content.0.text'), true);
            $this->assertIsArray($createPayload);
            $this->assertSame('default-row', $createPayload['record']['title']);
            $this->assertSame(1, $createPayload['version']);
            $this->assertSame(1, DB::table('default_writable_items')->count(), '默认连接资源必须真实落库');
        } finally {
            $panel->resources($originalResources);
            WritableTestResource::$queryConnectionOverride = null;
            WritableItem::$connectionOverride = null;
            ResourceToolRegistry::flush();
            DB::purge('w35_alt');
            @unlink($file);
        }
    }

    /**
     * @param  list<array{connection: string|null, sql: string}>  $observed
     * @return list<string>
     */
    private function versionTableQueriesOn(array $observed, string $connection): array
    {
        return array_values(array_map(
            static fn (array $row): string => $row['sql'],
            array_filter(
                $observed,
                static fn (array $row): bool => $row['connection'] === $connection
                    && str_contains($row['sql'], WriteVersionStore::TABLE),
            ),
        ));
    }

    // ---------------------------------------------------------------------
    // 投影保护（第九轮）：显式投影不得被默认 table.* 覆盖
    // ---------------------------------------------------------------------

    public function test_mcp_list_and_get_preserve_resource_projection_when_write_tools_enabled(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';

        // 数据库原值为 'named update'；资源查询把它脱敏/替换成 'public-title'，并只放行 status='draft'。
        $record = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $id = (int) $record->getKey();

        $user = $this->actor();
        $token = $user->createToken('projection', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        WritableTestResource::$projectionOverride = 'mask';

        // list：真实 /mcp
        $listResp = $this->callMcpTool($token, $listName, []);
        $listResp->assertOk();
        $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
        $this->assertIsArray($listPayload, 'list 返回非结构化：'.(string) $listResp->json('result.content.0.text'));
        $row = collect($listPayload['records'])->firstWhere('id', $id);
        $this->assertNotNull($row, 'list 未返回目标记录');
        $this->assertSame('public-title', $row['title'], 'list 必须保留资源查询的脱敏投影，不能被原值覆盖');
        $this->assertArrayHasKey('version', $row);
        $this->assertSame(0, $row['version']);
        $this->assertArrayNotHasKey('status', $row, 'list 不得泄露投影之外的 status');
        $this->assertArrayNotHasKey('body', $row);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertSame(['id', 'title'], array_keys($listPayload['columns']), 'columns 元数据也应只含投影字段');

        // get：真实 /mcp
        $getResp = $this->callMcpTool($token, $getName, ['id' => $id]);
        $getResp->assertOk();
        $getPayload = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($getPayload, 'get 返回非结构化：'.(string) $getResp->json('result.content.0.text'));
        $this->assertSame('public-title', $getPayload['record']['title'], 'get 必须保留脱敏投影');
        $this->assertSame(0, $getPayload['version']);
        $this->assertArrayNotHasKey('status', $getPayload['record'], 'get 不得泄露投影之外的 status');
        $this->assertArrayNotHasKey('body', $getPayload['record']);
        $this->assertSame(['id', 'title'], array_keys($getPayload['columns']));
    }

    public function test_projection_without_primary_key_falls_back_to_version_zero(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';

        $record = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $id = (int) $record->getKey();

        $this->actingAs($this->actor(), 'web');
        WritableTestResource::$projectionOverride = 'no_key';

        $listed = $this->invokeExecute($this->toolByName($listName), new McpRequest([]));
        $row = collect($listed['records'])->first();
        $this->assertNotNull($row);
        $this->assertSame('public-title', $row['title']);
        $this->assertSame(0, $row['version'], '投影未含主键时 version 应回退 0 而非报错');
        $this->assertArrayNotHasKey('id', $row, '未投影主键则不应输出 id');
        $this->assertArrayNotHasKey('status', $row);

        $got = $this->invokeExecute($this->toolByName($getName), new McpRequest(['id' => $id]));
        $this->assertSame('public-title', $got['record']['title']);
        $this->assertSame(0, $got['version'], 'get 投影未含主键同样回退 0');
        $this->assertArrayNotHasKey('status', $got['record']);
    }

    public function test_write_toggle_only_adds_version_field_when_projection_present(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';

        $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $this->actingAs($this->actor(), 'web');
        WritableTestResource::$projectionOverride = 'mask';

        config(['cmf-agent.resource_tools.write_tools.enabled' => true]);
        $on = $this->invokeExecute($this->toolByName($listName), new McpRequest([]));
        $onRow = collect($on['records'])->first();
        $this->assertNotNull($onRow);
        $this->assertArrayHasKey('version', $onRow);
        $this->assertSame('public-title', $onRow['title']);
        $this->assertArrayNotHasKey('status', $onRow);

        config(['cmf-agent.resource_tools.write_tools.enabled' => false]);
        $off = $this->invokeExecute($this->toolByName($listName), new McpRequest([]));
        $offRow = collect($off['records'])->first();
        $this->assertNotNull($offRow);
        $this->assertArrayNotHasKey('version', $offRow);
        $this->assertSame('public-title', $offRow['title']);
        $this->assertArrayNotHasKey('status', $offRow);

        $onWithoutVersion = $onRow;
        unset($onWithoutVersion['version'], $onWithoutVersion['snapshot']);
        $this->assertSame($offRow, $onWithoutVersion, '开/关写工具除多一个版本字段外，记录投影应完全一致');
        $this->assertSame(array_keys($off['columns']), array_keys($on['columns']));
    }

    // ---------------------------------------------------------------------
    // 投影解析收尾（第十轮）：隐式别名 & 全局作用域投影
    // ---------------------------------------------------------------------

    public function test_implicit_alias_projection_is_preserved_with_and_without_write_tools(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';

        // 数据库原值 'named update'；资源查询用 SQLite 隐式别名（无 AS）脱敏为 'public-title'，仅放行 status='draft'。
        $record = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $id = (int) $record->getKey();

        $user = $this->actor();
        $token = $user->createToken('implicit', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        WritableTestResource::$projectionOverride = 'implicit';

        // 开启写工具（默认开启）：隐式别名也必须保留脱敏 title 与 version，且不泄露投影外字段。
        config(['cmf-agent.resource_tools.write_tools.enabled' => true]);

        $listResp = $this->callMcpTool($token, $listName, []);
        $listResp->assertOk();
        $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
        $this->assertIsArray($listPayload, 'list 返回非结构化：'.(string) $listResp->json('result.content.0.text'));
        $row = collect($listPayload['records'])->firstWhere('id', $id);
        $this->assertNotNull($row, 'list 未返回目标记录');
        $this->assertSame('public-title', $row['title'], '隐式别名（无 AS）也必须保留脱敏 title，不能丢字段');
        $this->assertArrayHasKey('version', $row);
        $this->assertArrayNotHasKey('status', $row);
        $this->assertArrayNotHasKey('body', $row);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertSame(['id', 'title'], array_keys($listPayload['columns']), '隐式别名下 columns 也必须包含 title');

        $getResp = $this->callMcpTool($token, $getName, ['id' => $id]);
        $getResp->assertOk();
        $getPayload = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($getPayload, 'get 返回非结构化：'.(string) $getResp->json('result.content.0.text'));
        $this->assertSame('public-title', $getPayload['record']['title'], 'get 隐式别名也必须保留脱敏 title');
        $this->assertSame(['id', 'title'], array_keys($getPayload['columns']));

        // 关闭写工具：同样必须保留 title，且无版本字段。
        config(['cmf-agent.resource_tools.write_tools.enabled' => false]);

        $offList = $this->callMcpTool($token, $listName, []);
        $offList->assertOk();
        $offPayload = json_decode((string) $offList->json('result.content.0.text'), true);
        $this->assertIsArray($offPayload);
        $offRow = collect($offPayload['records'])->firstWhere('id', $id);
        $this->assertNotNull($offRow);
        $this->assertSame('public-title', $offRow['title']);
        $this->assertArrayNotHasKey('version', $offRow);

        $offGet = $this->callMcpTool($token, $getName, ['id' => $id]);
        $offGet->assertOk();
        $offGetPayload = json_decode((string) $offGet->json('result.content.0.text'), true);
        $this->assertIsArray($offGetPayload);
        $this->assertSame('public-title', $offGetPayload['record']['title']);
        $this->assertArrayNotHasKey('version', $offGetPayload);
    }

    public function test_global_scope_projection_keeps_version_and_does_not_double_apply(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';
        $versionTable = \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE;

        // 草稿记录（在作用域内）与一条 live 记录（应被作用域排除）。
        $draft = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $draftId = (int) $draft->getKey();
        $live = $this->makeRecord(['title' => 'named live', 'status' => 'live']);
        $liveId = (int) $live->getKey();

        // 版本表里草稿记录真实版本为 1。
        DB::table($versionTable)->insert([
            'resource' => WritableItem::class,
            'record_key' => (string) $draftId,
            'version' => 1,
        ]);

        $user = $this->actor();
        $token = $user->createToken('global-scope', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        WritableTestResource::$projectionOverride = 'scope';

        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $listResp = $this->callMcpTool($token, $listName, []);
        $listResp->assertOk();
        $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
        $this->assertIsArray($listPayload, 'list 返回非结构化：'.(string) $listResp->json('result.content.0.text'));
        $row = collect($listPayload['records'])->firstWhere('id', $draftId);
        $this->assertNotNull($row, 'list 未返回草稿记录');
        $this->assertSame('public-title', $row['title'], '全局作用域里的脱敏投影必须保留');
        $this->assertSame(1, $row['version'], '全局作用域投影下版本必须与 DB 一致（非 0）');
        $this->assertArrayNotHasKey('status', $row, '不得泄露投影外的 status');
        $this->assertNull(collect($listPayload['records'])->firstWhere('id', $liveId), '非 draft 记录应被作用域排除');
        $this->assertSame(['id', 'title'], array_keys($listPayload['columns']));

        // 版本必须并入同一条记录 SQL（含作用域过滤），且作用域过滤条件只出现一次（不重复应用）。
        // 只检查带脱敏投影的作用域查询；完整快照重载按已授权主键取原始记录，
        // 故意不重复应用作用域过滤，因此不纳入“status 只出现一次”的断言。
        $recordSql = array_values(array_filter($statements, static fn (string $sql): bool =>
            str_contains($sql, 'from "writable_items"') && str_contains(strtolower($sql), 'public-title')));
        $this->assertNotEmpty($recordSql, '未捕获到作用域投影查询');
        foreach ($recordSql as $sql) {
            $this->assertSame(1, substr_count(strtolower($sql), 'status'), '作用域过滤条件不得被重复应用：'.$sql);
        }

        $getResp = $this->callMcpTool($token, $getName, ['id' => $draftId]);
        $getResp->assertOk();
        $getPayload = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($getPayload, 'get 返回非结构化：'.(string) $getResp->json('result.content.0.text'));
        $this->assertSame('public-title', $getPayload['record']['title']);
        $this->assertSame(1, $getPayload['version'], 'get 在全局作用域投影下版本必须为 1');

        // 作用域外的 live 记录：get 必须按“记录不存在”拒绝，且不泄露。
        $this->actingAs($user, 'web');

        try {
            $this->invokeExecute($this->toolByName($getName), new McpRequest(['id' => $liveId]));
            $this->fail('作用域外的记录不应可读');
        } catch (ToolRejection $e) {
            $this->assertStringContainsString('记录不存在或无权访问', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // 投影解析收尾（第十一轮）：单条 selectRaw 内多个顶层列
    // ---------------------------------------------------------------------

    public function test_raw_select_with_multiple_top_level_columns_keeps_version_and_columns(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';
        $versionTable = \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE;

        // 数据库原值 'named update'；资源查询用一条 selectRaw 同时选出主键与脱敏 title（隐式别名），仅放行 draft。
        $record = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $id = (int) $record->getKey();

        // 真实版本为 1，用于证明单条 selectRaw 多列时版本子查询未被丢弃。
        DB::table($versionTable)->insert([
            'resource' => WritableItem::class,
            'record_key' => (string) $id,
            'version' => 1,
        ]);

        $user = $this->actor();
        $token = $user->createToken('raw-select', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        WritableTestResource::$projectionOverride = 'raw';
        config(['cmf-agent.resource_tools.write_tools.enabled' => true]);

        // list 第 1 页：有记录，必须返回 id/title/version，且不泄露投影外字段。
        $listResp = $this->callMcpTool($token, $listName, []);
        $listResp->assertOk();
        $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
        $this->assertIsArray($listPayload, 'list 返回非结构化：'.(string) $listResp->json('result.content.0.text'));
        $row = collect($listPayload['records'])->firstWhere('id', $id);
        $this->assertNotNull($row, 'list 未返回目标记录');
        $this->assertSame('public-title', $row['title'], '单条 selectRaw 多列时 title 不能丢');
        $this->assertSame(1, $row['version'], '单条 selectRaw 多列时版本必须与 DB 一致（非 0）');
        $this->assertArrayNotHasKey('status', $row);
        $this->assertArrayNotHasKey('body', $row);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertSame(['id', 'title'], array_keys($listPayload['columns']), '有记录时 columns 必须含 id/title');

        // list 第 2 页：空页，columns 元数据仍必须包含 id/title（不能只剩 title）。
        $emptyResp = $this->callMcpTool($token, $listName, ['page' => 2]);
        $emptyResp->assertOk();
        $emptyPayload = json_decode((string) $emptyResp->json('result.content.0.text'), true);
        $this->assertIsArray($emptyPayload);
        $this->assertSame([], $emptyPayload['records'], '第 2 页应为空');
        $this->assertSame(1, $emptyPayload['total']);
        $this->assertSame(['id', 'title'], array_keys($emptyPayload['columns']), '空页 columns 元数据也必须含 id/title');

        // get：同样保留 id/title/version。
        $getResp = $this->callMcpTool($token, $getName, ['id' => $id]);
        $getResp->assertOk();
        $getPayload = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($getPayload, 'get 返回非结构化：'.(string) $getResp->json('result.content.0.text'));
        $this->assertSame('public-title', $getPayload['record']['title']);
        $this->assertSame(1, $getPayload['version'], 'get 单条 selectRaw 多列时版本必须为 1');
        $this->assertArrayNotHasKey('status', $getPayload['record']);
        $this->assertSame(['id', 'title'], array_keys($getPayload['columns']));
    }

    // ---------------------------------------------------------------------
    // 投影解析收尾（第十二轮）：SQLite 反斜杠结尾字符串不得吞掉结束引号/逗号
    // ---------------------------------------------------------------------

    public function test_backslash_terminated_string_projection_keeps_primary_key_and_version(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';
        $getName = $slug.'_get';
        $versionTable = \Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE;

        // 数据库原值 'named update'；资源查询用 SQLite 合法投影 'public\' AS title（字符串以反斜杠结尾）+ writable_items.id。
        $record = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $id = (int) $record->getKey();

        DB::table($versionTable)->insert([
            'resource' => WritableItem::class,
            'record_key' => (string) $id,
            'version' => 1,
        ]);

        $user = $this->actor();
        $token = $user->createToken('raw-backslash', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        WritableTestResource::$projectionOverride = 'raw_backslash';

        // ---- 开启写工具 ----
        config(['cmf-agent.resource_tools.write_tools.enabled' => true]);

        $listResp = $this->callMcpTool($token, $listName, []);
        $listResp->assertOk();
        $listPayload = json_decode((string) $listResp->json('result.content.0.text'), true);
        $this->assertIsArray($listPayload, 'list 返回非结构化：'.(string) $listResp->json('result.content.0.text'));
        $row = collect($listPayload['records'])->firstWhere('id', $id);
        $this->assertNotNull($row, 'list 未返回目标记录（反斜杠结尾字符串导致主键被吞）');
        $this->assertSame('public\\', $row['title'], '反斜杠结尾字符串别名必须被保留');
        $this->assertSame(1, $row['version'], '反斜杠结尾字符串下版本必须与 DB 一致（主键在场）');
        $this->assertArrayNotHasKey('status', $row);
        $this->assertArrayNotHasKey('body', $row);
        $this->assertArrayNotHasKey('secret', $row);
        $this->assertSame(['id', 'title'], array_keys($listPayload['columns']));

        $emptyResp = $this->callMcpTool($token, $listName, ['page' => 2]);
        $emptyResp->assertOk();
        $emptyPayload = json_decode((string) $emptyResp->json('result.content.0.text'), true);
        $this->assertIsArray($emptyPayload);
        $this->assertSame([], $emptyPayload['records'], '第 2 页应为空');
        $this->assertSame(1, $emptyPayload['total']);
        $this->assertSame(['id', 'title'], array_keys($emptyPayload['columns']), '空页 columns 不得为空，须含 id/title');

        $getResp = $this->callMcpTool($token, $getName, ['id' => $id]);
        $getResp->assertOk();
        $getPayload = json_decode((string) $getResp->json('result.content.0.text'), true);
        $this->assertIsArray($getPayload, 'get 返回非结构化：'.(string) $getResp->json('result.content.0.text'));
        $this->assertSame('public\\', $getPayload['record']['title']);
        $this->assertSame(1, $getPayload['version'], 'get 反斜杠结尾字符串下版本必须为 1');
        $this->assertArrayNotHasKey('status', $getPayload['record']);
        $this->assertSame(['id', 'title'], array_keys($getPayload['columns']));

        // ---- 关闭写工具 ----
        config(['cmf-agent.resource_tools.write_tools.enabled' => false]);

        $offList = $this->callMcpTool($token, $listName, []);
        $offList->assertOk();
        $offPayload = json_decode((string) $offList->json('result.content.0.text'), true);
        $this->assertIsArray($offPayload);
        $offRow = collect($offPayload['records'])->firstWhere('id', $id);
        $this->assertNotNull($offRow);
        $this->assertSame('public\\', $offRow['title']);
        $this->assertArrayNotHasKey('version', $offRow);
        $this->assertSame(['id', 'title'], array_keys($offPayload['columns']));

        $offGet = $this->callMcpTool($token, $getName, ['id' => $id]);
        $offGet->assertOk();
        $offGetPayload = json_decode((string) $offGet->json('result.content.0.text'), true);
        $this->assertIsArray($offGetPayload);
        $this->assertSame('public\\', $offGetPayload['record']['title']);
        $this->assertArrayNotHasKey('version', $offGetPayload);
    }

    // ---------------------------------------------------------------------
    // 复审 R2：全局作用域改写主键投影（投影主键 ≠ 真实主键）必须整条链路 fail closed
    // ---------------------------------------------------------------------

    public function test_key_rewriting_global_scope_is_rejected_by_get_list_and_update(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $getName = $slug.'_get';
        $listName = $slug.'_list';
        $update = $this->toolByName($slug.'_update');

        // A：真实 id=1、quantity=2（作用域投影后主键变 2）；B：真实 id=2、quantity=1（投影后主键变 1）。
        $recordA = $this->makeRecord(['title' => 'row-A', 'quantity' => 2]);
        $recordB = $this->makeRecord(['title' => 'row-B', 'quantity' => 1]);
        $idA = (int) $recordA->getKey();
        $idB = (int) $recordB->getKey();

        $user = $this->actor();
        $token = $user->createToken('key-projection', ['read', 'write', 'tool:'.$listName, 'tool:'.$getName])->plainTextToken;

        // 作用域生效前正常读取 A：这正是评审用来发起 update 的有效 v2 快照与版本。
        $readable = $this->decodedMcp($token, $getName, ['id' => $idA]);
        $snapshot = (string) ($readable['snapshot'] ?? '');
        $versionBefore = (int) ($readable['version'] ?? -1);
        $this->assertStringStartsWith('v2:', $snapshot, '读取 A 必须返回 v2 快照');
        $storedBefore = $this->storedVersion($idA);

        // 模型级全局作用域把主键投影改写成 quantity。
        WritableItem::$keyProjectionScope = true;

        $this->actingAs($user, 'web');

        // get：投影主键与内部真实主键不一致 → 拒绝，且不得返回错配身份。
        try {
            $this->invokeExecute($this->toolByName($getName), new McpRequest(['id' => $idA]));
            $this->fail('投影主键被全局作用域改写时 get 本应拒绝。');
        } catch (ToolRejection $e) {
            $this->assertStringContainsString('资源投影主键不可信', $e->getMessage());
        }

        // list：同样不得把投影主键当成记录身份输出。
        try {
            $this->invokeExecute($this->toolByName($listName), new McpRequest([]));
            $this->fail('投影主键被全局作用域改写时 list 本应拒绝。');
        } catch (ToolRejection $e) {
            $this->assertStringContainsString('资源投影主键不可信', $e->getMessage());
        }

        // update：评审反例——修复前这里会写成功，响应 record.id=2 与实际写入的 A(id=1) 不一致。
        try {
            $this->invokeExecute($update, new McpRequest([
                'id' => $idA,
                'title' => 'changed-A',
                'expected_snapshot' => $snapshot,
                'expected_version' => $versionBefore,
            ]));
            $this->fail('投影主键被全局作用域改写时 update 本应拒绝，绝不能写入后回显错配身份。');
        } catch (ToolRejection $e) {
            $this->assertStringContainsString('资源投影主键不可信', $e->getMessage());
        }

        // 拒绝之后：A/B 两行业务数据、真实版本都不得变化。
        $this->assertSame('row-A', DB::table('writable_items')->where('id', $idA)->value('title'));
        $this->assertSame(2, (int) DB::table('writable_items')->where('id', $idA)->value('quantity'));
        $this->assertSame('row-B', DB::table('writable_items')->where('id', $idB)->value('title'));
        $this->assertSame(1, (int) DB::table('writable_items')->where('id', $idB)->value('quantity'));
        $this->assertSame($storedBefore, $this->storedVersion($idA), '被拒绝的 update 不得推进版本');
        $this->assertSame($storedBefore, $this->storedVersion($idB), 'B 的记录未被触碰');
    }

    /** 指定记录当前持久化的写入版本（无记录视为 0）。 */
    private function storedVersion(int $id): int
    {
        return (int) (DB::table(\Quansitech\Cmf\Agent\ResourceTools\Support\WriteVersionStore::TABLE)
            ->where('resource', WritableItem::class)
            ->where('record_key', (string) $id)
            ->value('version') ?? 0);
    }

    private function makeRecord(array $attributes = []): WritableItem
    {
        return WritableItem::query()->create(array_merge([
            'slug' => 'rec-'.Str::uuid(),
            'title' => '标题',
            'body' => '草稿正文',
            'quantity' => 1,
            'is_active' => false,
            'status' => 'draft',
        ], $attributes));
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
        // 读取快照是 update 的必填并发条件：测试辅助自动补上“当前记录快照”，
        // 让既有用例聚焦各自场景；缺失/过期/跨通道变化由专门用例覆盖。
        if ($tool instanceof ResourceUpdateTool) {
            $arguments = (array) $request->all();

            if (! array_key_exists('expected_snapshot', $arguments) && isset($arguments['id'])) {
                $record = WritableItem::query()->find($arguments['id']);
                $snapshot = $record instanceof WritableItem ? RecordSnapshot::for($record) : null;

                if ($snapshot !== null) {
                    $arguments['expected_snapshot'] = $snapshot;
                    $request = new McpRequest($arguments);
                }
            }
        }

        $method = new ReflectionMethod($tool, 'execute');
        $method->setAccessible(true);

        return $method->invoke($tool, $request);
    }

    private function makeUser(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Visible actor',
            'email' => 'writable@example.test',
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }

    private function grantPolicies(
        bool $viewAny = true,
        bool $view = true,
        bool $write = true,
        bool $create = true,
        bool $update = true,
    ): void {
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => true);
        Gate::define('viewAny', static fn (TestUser $user, mixed $record = null): bool => $viewAny);
        Gate::define('view', static fn (TestUser $user, mixed $record = null): bool => $view);
        Gate::define('write', static fn (TestUser $user): bool => $write);
        Gate::define('create', static fn (TestUser $user, mixed $record = null): bool => $create);
        Gate::define('update', static fn (TestUser $user, mixed $record = null): bool => $update);
    }

    private function actor(
        bool $viewAny = true,
        bool $view = true,
        bool $write = true,
        bool $create = true,
        bool $update = true,
    ): TestUser {
        $this->grantPolicies($viewAny, $view, $write, $create, $update);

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

    public function test_update_schema_marks_business_fields_optional_while_create_keeps_required(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $create = $this->toolByName($slug.'_create')->toArray()['inputSchema'];
        $update = $this->toolByName($slug.'_update')->toArray()['inputSchema'];

        // create：业务必填字段仍留在 schema.required。
        $this->assertContains('title', $create['required'] ?? [], 'create 的业务必填项应保留 required');

        // update：部分更新，业务字段不得出现在 schema.required（未提交的必填项不应被强制）。
        $business = ['slug', 'title', 'body', 'quantity', 'is_active', 'status', 'secret', 'sku'];
        foreach ($business as $field) {
            if (! array_key_exists($field, $update['properties'] ?? [])) {
                continue;
            }
            $this->assertNotContains($field, $update['required'] ?? [], "update 业务字段不得 required：{$field}");
        }
    }


    public function test_guarded_empty_fillable_never_exposes_explicit_write_fields(): void
    {
        WritableItem::$emptyFillable = true;
        config(['cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.write_fields' => ['title']]);
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        try {
            foreach ([['*'], ['title']] as $guarded) {
                WritableItem::$guardedOverride = $guarded;
                ResourceToolRegistry::flush();
                $props = $this->toolByName($slug.'_create')->toArray()['inputSchema']['properties'] ?? [];
                $this->assertArrayNotHasKey('title', (array) $props);
            }
        } finally {
            WritableItem::$emptyFillable = false;
            WritableItem::$guardedOverride = null;
            ResourceToolRegistry::flush();
        }
    }

    public function test_string_keys_keep_list_but_never_generate_get_or_update(): void
    {
        WritableItem::$stringKey = true;
        ResourceToolRegistry::flush();
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        try {
            $names = array_map(fn ($class) => (new $class)->name(), $this->generatedClasses());
            $this->assertContains($slug.'_list', $names);
            $this->assertNotContains($slug.'_get', $names);
            $this->assertNotContains($slug.'_update', $names);
        } finally {
            WritableItem::$stringKey = false;
            ResourceToolRegistry::flush();
        }
    }

    private function decodedMcp(string $token, string $tool, array $arguments): array
    {
        if (str_ends_with($tool, '_update') && ! array_key_exists('expected_snapshot', $arguments) && isset($arguments['id'])) {
            $record = WritableItem::query()->find($arguments['id']);

            if ($record instanceof WritableItem) {
                $snapshot = RecordSnapshot::for($record);

                if ($snapshot !== null) {
                    $arguments['expected_snapshot'] = $snapshot;
                }
            }
        }

        $response = $this->callMcpTool($token, $tool, $arguments);
        if ($response->status() !== 200) {
            $this->fail($tool.' HTTP '.$response->status().': '.$response->getContent());
        }
        $this->assertNotSame(true, $response->json('result.isError'), $tool.' '.json_encode($response->json()));
        $payload = json_decode((string) $response->json('result.content.0.text'), true);
        $this->assertIsArray($payload);
        return $payload;
    }

    public function test_mcp_bypass_key_root_and_relation_are_absent_from_all_outputs(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        Schema::table('writable_items', static function ($table): void {
            $table->unsignedBigInteger('category_id')->nullable();
        });
        $parent = $this->makeRecord(['title' => 'parent-public', 'body' => 'relation-private']);
        $record = $this->makeRecord(['title' => 'child-public', 'body' => 'root-private']);
        $record->forceFill(['category_id' => $parent->getKey()])->save();
        config([
            'cmf-agent.resource_tools.columns_bypass' => ['id', 'body', 'category.body'],
            'cmf-agent.resource_tools.resources.'.WritableTestResource::class.'.columns' => [
                'id' => 'ID', 'title' => 'Title', 'body' => 'Body', 'status' => 'Status',
                'category.title' => 'Parent', 'category.body' => 'Private parent',
            ],
        ]);
        ResourceToolRegistry::flush();
        $user = $this->actor();
        $token = $user->createToken('all', ['read', 'write', 'tool:'.$slug.'_list', 'tool:'.$slug.'_get', 'tool:'.$slug.'_create', 'tool:'.$slug.'_update'])->plainTextToken;
        $list = $this->decodedMcp($token, $slug.'_list', []);
        $get = $this->decodedMcp($token, $slug.'_get', ['id' => $record->getKey()]);
        $create = $this->decodedMcp($token, $slug.'_create', ['title' => 'created-public', 'status' => 'draft']);
        $update = $this->decodedMcp($token, $slug.'_update', ['id' => $record->getKey(), 'title' => 'changed-public']);
        foreach ([$list, $get] as $payload) {
            foreach (['id', 'body', 'category.body'] as $field) {
                $this->assertArrayNotHasKey($field, $payload['columns']);
            }
        }
        foreach ([$get['record'], $create['record'], $update['record'], ...$list['records']] as $row) {
            foreach (['id', 'body', 'category.body', 'version'] as $field) {
                $this->assertArrayNotHasKey($field, $row);
            }
        }
        foreach ([$create, $update] as $payload) {
            $this->assertNull($payload['id']);
            $this->assertArrayNotHasKey('version', $payload);
            $this->assertArrayNotHasKey('body', $payload['changed'] ?? []);
        }
        $this->assertArrayNotHasKey('version', $get);
        $this->assertSame('parent-public', $get['record']['category.title']);
        $all = json_encode([$list, $get, $create, $update]);
        $this->assertStringNotContainsString('root-private', $all);
        $this->assertStringNotContainsString('relation-private', $all);
        $this->assertSame('root-private', $record->fresh()->body);
        $this->assertSame('child-public', $update['changed']['title']['before']);
        $this->assertSame('changed-public', $update['changed']['title']['after']);
    }

    public function test_update_required_schema_and_mcp_null_blank_omitted_contract_agree(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $schema = $this->toolByName($slug.'_update')->toArray()['inputSchema'];
        $this->assertSame('string', $schema['properties']['title']['type']);
        $this->assertNotContains('title', $schema['required'] ?? []);
        $this->assertContains('null', (array) $schema['properties']['body']['type']);
        $create = $this->toolByName($slug.'_create')->toArray()['inputSchema'];
        $this->assertContains('title', $create['required']);
        $this->assertSame('string', $create['properties']['title']['type']);
        $record = $this->makeRecord(['title' => 'unchanged-title']);
        $user = $this->actor();
        $token = $user->createToken('update', ['read', 'write', 'tool:'.$slug.'_update'])->plainTextToken;
        $recordSnapshot = RecordSnapshot::for($record->fresh());
        foreach ([null, ''] as $value) {
            $response = $this->callMcpTool($token, $slug.'_update', ['id' => $record->getKey(), 'title' => $value, 'expected_snapshot' => $recordSnapshot])->assertOk();
            $this->assertTrue($response->json('result.isError'));
            $this->assertSame('unchanged-title', $record->fresh()->title);
        }
        $payload = $this->decodedMcp($token, $slug.'_update', ['id' => $record->getKey(), 'sku' => null]);
        $this->assertSame('unchanged-title', $payload['record']['title']);
        $this->assertNull($record->fresh()->sku);
        $omitted = $this->decodedMcp($token, $slug.'_update', ['id' => $record->getKey(), 'body' => 'no-title-change']);
        $this->assertSame('unchanged-title', $omitted['record']['title']);
        $this->assertSame('no-title-change', $record->fresh()->body);
    }

    public function test_page_limits_normalize_independently_before_minimum(): void
    {
        foreach ([0, -1, 'bad', [], true, 1.5, '2e1'] as $bad) {
            config(['cmf-agent.resource_tools.per_page_max' => $bad]);
            $options = \Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions::fromArray(['per_page_max' => 2]);
            $this->assertSame(1, $options->perPageMax);
            $this->assertSame(1, $options->resolvePerPage(50));
            config(['cmf-agent.resource_tools.per_page_max' => 2]);
            $options = \Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions::fromArray(['per_page_max' => $bad]);
            $this->assertSame(1, $options->perPageMax);
        }
        config(['cmf-agent.resource_tools.per_page_max' => '50']);
        $options = \Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions::fromArray(['per_page_max' => '2']);
        $this->assertSame(2, $options->perPageMax);
    }

    public function test_exclude_blocks_real_mcp_call_from_previously_granted_tool(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $record = $this->makeRecord(['title' => 'excluded-private']);
        $user = $this->actor();
        $token = $user->createToken('get', ['read', 'tool:'.$slug.'_get'])->plainTextToken;
        $this->decodedMcp($token, $slug.'_get', ['id' => $record->getKey()]);
        config(['cmf-agent.resource_tools.exclude' => [WritableTestResource::class]]);
        $response = $this->callMcpTool($token, $slug.'_get', ['id' => $record->getKey()]);
        $this->assertContains($response->status(), [200, 400]);
        if ($response->status() === 200) {
            $this->assertTrue($response->json('result.isError'));
        }
        $this->assertStringNotContainsString('excluded-private', $response->getContent());
    }

    // ---------------------------------------------------------------------
    // 第十二轮返修：跨通道快照防覆盖 & 快照边界（真实 /mcp）
    // ---------------------------------------------------------------------

    public function test_update_without_snapshot_is_rejected_at_real_mcp_entry(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $user = $this->actor();
        $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_create', 'tool:'.$slug.'_update'])->plainTextToken;

        $created = $this->decodedMcp($token, $slug.'_create', ['title' => 'A', 'status' => 'draft']);
        $response = $this->callMcpTool($token, $slug.'_update', ['id' => $created['id'], 'title' => 'B'])->assertOk();

        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString('expected_snapshot', (string) $response->json('result.content.0.text'));
        $this->assertSame('A', WritableItem::query()->find($created['id'])->title);
    }

    public function test_snapshot_detects_plain_model_update_between_agent_read_and_write(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $user = $this->actor();
        $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_create', 'tool:'.$slug.'_update'])->plainTextToken;

        $created = $this->decodedMcp($token, $slug.'_create', ['title' => 'A', 'status' => 'draft']);
        $id = (int) $created['id'];
        $snapshot = $created['snapshot'];
        $version = $created['version'];

        // 普通 Eloquent 写入（不经过 Agent、不推进版本表）。
        WritableItem::query()->whereKey($id)->update(['title' => 'plain-write']);

        $response = $this->callMcpTool($token, $slug.'_update', [
            'id' => $id,
            'title' => 'agent-write',
            'expected_snapshot' => $snapshot,
            'expected_version' => $version,
        ])->assertOk();

        $this->assertTrue($response->json('result.isError'), '普通写入改变业务字段后，旧快照必须冲突');
        $this->assertStringContainsString('记录已被他人修改', (string) $response->json('result.content.0.text'));
        $this->assertSame('plain-write', WritableItem::query()->find($id)->title);
    }

    public function test_snapshot_detects_unrelated_business_field_change(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $user = $this->actor();
        $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_get', 'tool:'.$slug.'_update'])->plainTextToken;

        $record = $this->makeRecord(['title' => 'keep-title', 'body' => 'old-body', 'status' => 'draft']);
        $id = (int) $record->getKey();
        $got = $this->decodedMcp($token, $slug.'_get', ['id' => $id]);

        // 改的是本次 update 没有提交的“无关业务字段”，旧快照仍必须冲突。
        WritableItem::query()->whereKey($id)->update(['body' => 'changed-elsewhere']);

        $response = $this->callMcpTool($token, $slug.'_update', [
            'id' => $id,
            'title' => 'new-title',
            'expected_snapshot' => $got['snapshot'],
        ])->assertOk();

        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString('记录已被他人修改', (string) $response->json('result.content.0.text'));
        $this->assertSame('keep-title', WritableItem::query()->find($id)->title);
    }

    public function test_snapshot_detects_change_to_bypass_field(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        config(['cmf-agent.resource_tools.columns_bypass' => ['secret']]);
        ResourceToolRegistry::flush();

        try {
            $user = $this->actor();
            $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_get', 'tool:'.$slug.'_update'])->plainTextToken;

            $record = $this->makeRecord(['title' => 'bypass-title', 'secret' => 's1', 'status' => 'draft']);
            $id = (int) $record->getKey();
            $got = $this->decodedMcp($token, $slug.'_get', ['id' => $id]);

            // 被 columns_bypass 保护的字段发生变化，也必须让旧快照冲突（保守拒绝）。
            WritableItem::query()->whereKey($id)->update(['secret' => 's2']);

            $response = $this->callMcpTool($token, $slug.'_update', [
                'id' => $id,
                'title' => 'changed',
                'expected_snapshot' => $got['snapshot'],
            ])->assertOk();

            $this->assertTrue($response->json('result.isError'));
            $this->assertStringContainsString('记录已被他人修改', (string) $response->json('result.content.0.text'));
        } finally {
            config(['cmf-agent.resource_tools.columns_bypass' => []]);
            ResourceToolRegistry::flush();
        }
    }

    public function test_consecutive_agent_updates_use_each_returned_snapshot(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $user = $this->actor();
        $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_create', 'tool:'.$slug.'_update'])->plainTextToken;

        $created = $this->decodedMcp($token, $slug.'_create', ['title' => 'A', 'status' => 'draft']);
        $id = (int) $created['id'];

        $first = $this->decodedMcp($token, $slug.'_update', [
            'id' => $id, 'title' => 'B', 'expected_snapshot' => $created['snapshot'], 'expected_version' => $created['version'],
        ]);
        $this->assertSame('B', $first['record']['title']);
        $this->assertSame($created['version'] + 1, $first['version']);

        $second = $this->decodedMcp($token, $slug.'_update', [
            'id' => $id, 'title' => 'C', 'expected_snapshot' => $first['snapshot'], 'expected_version' => $first['version'],
        ]);
        $this->assertSame('C', $second['record']['title']);
        $this->assertSame($first['version'] + 1, $second['version']);
        $this->assertSame('C', WritableItem::query()->find($id)->title);
    }


    // ---------------------------------------------------------------------
    // W14 返修：投影/脱敏下快照仍取完整真实记录 + 关键契约回归（真实 /mcp）
    // ---------------------------------------------------------------------

    public function test_get_and_list_snapshots_with_explicit_and_computed_projections_cover_full_record(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $user = $this->actor();
        $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_list', 'tool:'.$slug.'_get', 'tool:'.$slug.'_update'])->plainTextToken;

        try {
            foreach (['mask', 'raw'] as $mode) {
                WritableTestResource::$projectionOverride = $mode;
                ResourceToolRegistry::flush();

                $record = $this->makeRecord(['title' => '公开标题', 'body' => '隐私正文-'.$mode, 'status' => 'draft']);
                $id = (int) $record->getKey();
                $fullSnapshot = RecordSnapshot::for(WritableItem::query()->findOrFail($id));

                $got = $this->decodedMcp($token, $slug.'_get', ['id' => $id]);
                $list = $this->decodedMcp($token, $slug.'_list', []);
                $row = collect($list['records'])->firstWhere('id', $id);

                $this->assertNotNull($row, $mode.' list 必须返回目标记录');
                $this->assertSame($fullSnapshot, $got['snapshot'], $mode.' get 快照必须覆盖完整记录');
                $this->assertSame($fullSnapshot, $row['snapshot'], $mode.' list 快照必须覆盖完整记录');
                $this->assertArrayNotHasKey('body', $got['record'], $mode.' 输出必须保持投影脱敏');
                $this->assertArrayNotHasKey('body', $row, $mode.' 输出必须保持投影脱敏');

                // 用读取时快照直接 update：必须能对齐 update 锁内的完整记录快照。
                $updated = $this->decodedMcp($token, $slug.'_update', [
                    'id' => $id,
                    'title' => '写后标题-'.$mode,
                    'expected_snapshot' => $got['snapshot'],
                ]);
                $this->assertSame('public-title', $updated['record']['title'], $mode.' 写后输出仍须保持投影');
                $this->assertSame('写后标题-'.$mode, WritableItem::query()->find($id)->title);
                $this->assertSame('隐私正文-'.$mode, WritableItem::query()->find($id)->body);
            }
        } finally {
            WritableTestResource::$projectionOverride = null;
            ResourceToolRegistry::flush();
        }
    }

    public function test_masked_projection_old_snapshot_conflicts_with_hidden_body_change(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        WritableTestResource::$projectionOverride = 'mask';
        ResourceToolRegistry::flush();

        try {
            $user = $this->actor();
            $token = $user->createToken('rw', ['read', 'write', 'tool:'.$slug.'_get', 'tool:'.$slug.'_update'])->plainTextToken;

            $record = $this->makeRecord(['title' => '公开标题', 'body' => '原始正文', 'status' => 'draft']);
            $id = (int) $record->getKey();
            $got = $this->decodedMcp($token, $slug.'_get', ['id' => $id]);

            $this->assertArrayNotHasKey('body', $got['record'], '脱敏投影不得泄露 body');
            $staleSnapshot = $got['snapshot'];

            // 普通模型修改被投影隐藏的 body：不推进 Agent 版本，但完整快照必须变化。
            WritableItem::query()->whereKey($id)->update(['body' => 'ordinary-hidden-write']);

            $response = $this->callMcpTool($token, $slug.'_update', [
                'id' => $id,
                'title' => 'agent-write',
                'expected_snapshot' => $staleSnapshot,
            ])->assertOk();

            $this->assertTrue($response->json('result.isError'), '投影隐藏字段被普通写入改变后，旧快照必须冲突');
            $this->assertStringContainsString('记录已被他人修改', (string) $response->json('result.content.0.text'));
            $fresh = WritableItem::query()->find($id);
            $this->assertSame('ordinary-hidden-write', $fresh->body, '旧快照绝不能覆盖普通写入的新值');
            $this->assertSame('公开标题', $fresh->title, '冲突时 Agent 写入不得落库');
        } finally {
            WritableTestResource::$projectionOverride = null;
            ResourceToolRegistry::flush();
        }
    }

    public function test_real_mcp_rejects_filter_on_bypass_field(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $resourceKey = 'cmf-agent.resource_tools.resources.'.WritableTestResource::class;
        config([
            'cmf-agent.resource_tools.columns_bypass' => ['status'],
            $resourceKey.'.allowed_filters' => ['status'],
        ]);
        ResourceToolRegistry::flush();

        try {
            $this->makeRecord(['status' => 'draft']);
            $user = $this->actor();
            $token = $user->createToken('read', ['read', 'tool:'.$slug.'_list'])->plainTextToken;

            $response = $this->callMcpTool($token, $slug.'_list', ['filters' => ['status' => 'draft']])->assertOk();

            $this->assertTrue($response->json('result.isError'), '真实 /mcp 必须拒绝 bypass 字段过滤');
            $this->assertStringContainsString('status', (string) $response->json('result.content.0.text'));
        } finally {
            config([
                'cmf-agent.resource_tools.columns_bypass' => [],
                $resourceKey.'.allowed_filters' => [],
            ]);
            ResourceToolRegistry::flush();
        }
    }

    public function test_update_describe_omits_id_when_primary_key_is_bypassed(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        config(['cmf-agent.resource_tools.columns_bypass' => ['id']]);
        ResourceToolRegistry::flush();

        try {
            $text = (string) $this->toolByName($slug.'_update')->describe(['id' => 987654, 'title' => '摘要']);

            $this->assertStringContainsString('摘要', $text);
            $this->assertStringNotContainsString('987654', $text, '主键 bypass 时 describe 不得回显主键值');
        } finally {
            config(['cmf-agent.resource_tools.columns_bypass' => []]);
            ResourceToolRegistry::flush();
        }
    }



    // ---------------------------------------------------------------------
    // R1 资源读取竞态 / ABA：输出记录体 + 完整快照必须绑定同一受保护读取状态
    //
    // 以下为「可控交错」：用 DB::beforeExecuting 在“输出记录体查询（含 __agent_version）”执行前
    // 注入一次同连接普通 Eloquent 写入（不推进 Agent 版本），再用 DB::listen 在该 SQL 执行后把值
    // 写回，构造 A→B→A 的 ABA 交错。这是确定性交错，不是真实双连接并发/锁竞争证明（真实
    // MySQL/PG 并发、读写分离、软删除、复合主键等见残留风险清单）。
    // ---------------------------------------------------------------------

    /**
     * 在“输出记录体查询（含 __agent_version）”执行前写入 $newTitle，执行后按需写回 $revertTitle。
     * 通过连接级事件实现确定性交错；结束后 disarm 回调，避免影响后续查询/测试。
     */
    private function withBodyReadInterleave(int $id, string $newTitle, ?string $revertTitle, callable $run): mixed
    {
        $connection = DB::connection();
        $state = (object) ['armed' => true, 'wroteNew' => false, 'reverted' => false];
        $isBody = static function (string $sql): bool {
            $sql = strtolower($sql);

            return str_contains($sql, 'writable_items') && str_contains($sql, '__agent_version');
        };

        $connection->beforeExecuting(function ($query, $bindings, $conn) use ($state, $isBody, $id, $newTitle): void {
            if (! $state->armed || $state->wroteNew) {
                return;
            }

            if (! $isBody((string) $query)) {
                return;
            }

            $state->wroteNew = true;

            // 同连接普通写入：不触碰版本表，不推进 Agent 版本。
            DB::table('writable_items')->where('id', $id)->update(['title' => $newTitle]);
        });

        $connection->listen(function ($query) use ($state, $isBody, $id, $revertTitle): void {
            if (! $state->armed || ! $state->wroteNew || $state->reverted) {
                return;
            }

            if (! $isBody((string) $query->sql)) {
                return;
            }

            $state->reverted = true;

            if ($revertTitle !== null) {
                DB::table('writable_items')->where('id', $id)->update(['title' => $revertTitle]);
            }
        });

        try {
            return $run();
        } finally {
            $state->armed = false;
        }
    }

    /** Real MySQL only. Runner supplies a disposable agent_rr_test_* schema, never a project database. */
    public function test_mysql_rr_get_explicit_projection_inside_outer_transaction(): void
    {
        $this->assertMysqlRrProjection('get');
    }

    public function test_mysql_rr_list_explicit_projection_inside_outer_transaction(): void
    {
        $this->assertMysqlRrProjection('list');
    }

    private function assertMysqlRrProjection(string $kind): void
    {
        if (! getenv('AGENT_RR_DATABASE')) {
            $this->markTestSkipped('Opt-in real MySQL RR test: run tests/mysql-rr-runner.php.');
        }

        $database = (string) getenv('AGENT_RR_DATABASE');
        $this->assertMatchesRegularExpression('/^agent_rr_test_[a-f0-9]+$/', $database);
        $user = $this->actor();
        $this->actingAs($user);
        $previousDefault = DB::getDefaultConnection();
        $mysql = [
            'driver' => 'mysql', 'host' => getenv('AGENT_RR_HOST'), 'port' => 3306,
            'database' => $database, 'username' => getenv('AGENT_RR_USER'),
            'password' => getenv('AGENT_RR_PASSWORD'), 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
        ];
        config(['database.connections.rr_reader' => $mysql, 'database.connections.rr_writer' => $mysql]);
        DB::setDefaultConnection('rr_reader');
        $reader = DB::connection('rr_reader');
        $writer = DB::connection('rr_writer');

        try {
            foreach ([$reader, $writer] as $connection) {
                $connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $info = $connection->selectOne('SELECT VERSION() AS version, @@session.transaction_isolation AS isolation_level, CONNECTION_ID() AS connection_id');
                fwrite(STDOUT, json_encode($info, JSON_UNESCAPED_SLASHES).PHP_EOL);
                $this->assertSame('REPEATABLE-READ', $info->isolation_level);
            }
            $this->assertNotSame($reader->selectOne('SELECT CONNECTION_ID() AS id')->id, $writer->selectOne('SELECT CONNECTION_ID() AS id')->id);
            (require __DIR__.'/../Fixtures/migrations/2025_01_05_000000_create_writable_items_table.php')->up();
            (require __DIR__.'/../../database/migrations/2026_12_12_000001_create_cmf_agent_write_versions_table.php')->up();
            WritableTestResource::$projectionOverride = 'identity';
            $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);

            foreach ([$kind] as $kind) {
                $record = $this->makeRecord(['title' => 'A', 'status' => 'draft']);
                $id = $record->getKey();
                $reader->beginTransaction();
                try {
                    // Establish the old RR read view in an outer transaction (also covers nested get).
                    $reader->table('writable_items')->count();
                    $this->assertSame('A', $reader->table('writable_items')->where('id', $id)->value('title'));
                    // Independent physical connection, autocommit: ordinary writer does not advance Agent version.
                    $writer->table('writable_items')->where('id', $id)->update(['title' => 'B']);
                    $this->assertSame('A', $reader->table('writable_items')->where('id', $id)->value('title'), 'Old read view must really remain A');
                    $current = (new WritableItem)->setConnection('rr_writer')->newQuery()->findOrFail($id);
                    $snapshotB = RecordSnapshot::for($current);
                    $payload = $this->invokeExecute($this->toolByName($slug.'_'.$kind), new McpRequest($kind === 'get' ? ['id' => $id] : []));
                    $body = $kind === 'get' ? $payload['record'] : collect($payload['records'])->firstWhere('id', $id);
                    $snapshot = $kind === 'get' ? ($payload['snapshot'] ?? null) : ($body['snapshot'] ?? null);
                    fwrite(STDOUT, json_encode(['kind' => $kind, 'body_title' => $body['title'], 'snapshot_is_B' => $snapshot === $snapshotB, 'outer_transaction_level' => $reader->transactionLevel()]).PHP_EOL);
                    $this->assertSame('B', $body['title'], $kind.': must not return old body(A) with current snapshot(B)');
                    $this->assertSame($snapshotB, $snapshot);
                    $this->assertSame(1, $reader->transactionLevel());
                } finally {
                    $reader->rollBack();
                }
                $writer->table('writable_items')->where('id', $id)->delete();
            }
        } finally {
            WritableTestResource::$projectionOverride = null;
            DB::setDefaultConnection($previousDefault);
            $reader->getSchemaBuilder()->dropIfExists('writable_items');
            $reader->getSchemaBuilder()->dropIfExists('cmf_agent_write_versions');
            DB::purge('rr_reader');
            DB::purge('rr_writer');
        }
    }

    public function test_get_aba_interleave_never_returns_stale_body_with_new_snapshot(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $getName = $slug.'_get';
        $updateName = $slug.'_update';

        $user = $this->actor();
        $token = $user->createToken('aba-get', ['read', 'write', 'tool:'.$getName, 'tool:'.$updateName])->plainTextToken;

        $record = $this->makeRecord(['title' => 'A-old', 'status' => 'draft']);
        $id = (int) $record->getKey();

        // 交错：body 读取前写 B-plain，body 读取后写回 A-old（ABA）。
        $got = $this->withBodyReadInterleave($id, 'B-plain', 'A-old', fn (): array => $this->decodedMcp($token, $getName, ['id' => $id]));

        // 交错结束时库中已还原为 A-old。
        $this->assertSame('A-old', WritableItem::query()->findOrFail($id)->title, 'ABA 交错结束应把值写回 A-old');
        // 前置：输出记录体确实读到交错的 B-plain（证明交错生效）。
        $this->assertSame('B-plain', $got['record']['title'], '前置：输出记录体必须读到交错的 B-plain');

        // 核心断言：记录体为 B 时，返回的快照绝不能是被还原后的 A 状态（即不得 body(B)+snapshot(A)）。
        $currentSnapshotA = RecordSnapshot::for(WritableItem::query()->findOrFail($id));
        $this->assertNotNull($got['snapshot']);
        $this->assertNotSame($currentSnapshotA, $got['snapshot'], 'ABA：输出记录体为 B 时快照绝不能是被还原的 A 状态');

        // 用该快照更新：快照对应 B，当前库为 A-old → 必须冲突拒绝，普通写入 A-old 必须保留。
        $upd = $this->callMcpTool($token, $updateName, [
            'id' => $id,
            'title' => 'C-agent',
            'expected_snapshot' => $got['snapshot'],
        ]);
        $this->assertSame(200, $upd->status());
        $this->assertTrue((bool) $upd->json('result.isError'), '携带 body(B) 快照的更新在当前 A 上必须冲突失败');
        $this->assertSame('A-old', WritableItem::query()->findOrFail($id)->title, '不得用旧记录体快照覆盖普通写入的 A');
    }

    public function test_list_aba_interleave_never_returns_stale_row_body_with_new_snapshot(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';

        $user = $this->actor();
        $updateName = $slug.'_update';
        $token = $user->createToken('aba-list', ['read', 'write', 'tool:'.$listName, 'tool:'.$updateName])->plainTextToken;

        $a = $this->makeRecord(['title' => 'A-old', 'status' => 'draft']);
        $b = $this->makeRecord(['title' => 'B-old', 'status' => 'draft']);
        $idA = (int) $a->getKey();
        $idB = (int) $b->getKey();

        $list = $this->withBodyReadInterleave($idA, 'A-new', 'A-old', fn (): array => $this->decodedMcp($token, $listName, []));

        $this->assertSame('A-old', WritableItem::query()->findOrFail($idA)->title, 'ABA 交错结束应把值写回 A-old');

        $rowA = collect($list['records'])->firstWhere('id', $idA);
        $this->assertNotNull($rowA, 'list 未返回目标记录');
        $this->assertSame('A-new', $rowA['title'], '前置：list 该行记录体必须读到交错的 A-new');
        $this->assertNotSame(
            RecordSnapshot::for(WritableItem::query()->findOrFail($idA)),
            $rowA['snapshot'],
            'ABA list：行体为 A-new 时该行快照绝不能是被还原的 A-old 状态'
        );

        $update = $this->callMcpTool($token, $updateName, [
            'id' => $idA, 'title' => 'C-agent', 'expected_snapshot' => $rowA['snapshot'],
        ]);
        $this->assertSame(200, $update->status());
        $this->assertTrue((bool) $update->json('result.isError'), 'list ABA snapshot must conflict after restore to A-old');
        $this->assertSame('A-old', WritableItem::query()->findOrFail($idA)->title);

        $rowB = collect($list['records'])->firstWhere('id', $idB);
        $this->assertNotNull($rowB);
        $this->assertSame('B-old', $rowB['title']);
        $this->assertSame(
            RecordSnapshot::for(WritableItem::query()->findOrFail($idB)),
            $rowB['snapshot'],
            '未受影响行的快照必须与完整记录一致'
        );
    }

    public function test_get_snapshot_reflects_plain_write_seen_by_body_so_update_succeeds(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $getName = $slug.'_get';
        $updateName = $slug.'_update';

        $user = $this->actor();
        $token = $user->createToken('aba-pos', ['read', 'write', 'tool:'.$getName, 'tool:'.$updateName])->plainTextToken;

        $record = $this->makeRecord(['title' => 'A-old', 'status' => 'draft']);
        $id = (int) $record->getKey();

        // 仅前置写 B-plain（不回写）：body、快照、当前库都应是 B-plain。
        $got = $this->withBodyReadInterleave($id, 'B-plain', null, fn (): array => $this->decodedMcp($token, $getName, ['id' => $id]));

        $this->assertSame('B-plain', $got['record']['title'], '输出记录体读到 B-plain');
        $this->assertSame('B-plain', WritableItem::query()->findOrFail($id)->title, '普通写入 B-plain 已落库');
        $this->assertSame(
            RecordSnapshot::for(WritableItem::query()->findOrFail($id)),
            $got['snapshot'],
            '快照必须与输出记录体同源（均为 B-plain），不得误判为陈旧'
        );

        // 携带与当前一致的快照更新必须成功（快照与记录体同源，不产生误冲突）。
        $updated = $this->decodedMcp($token, $updateName, [
            'id' => $id,
            'title' => 'C-agent',
            'expected_snapshot' => $got['snapshot'],
        ]);
        $this->assertSame('C-agent', WritableItem::query()->findOrFail($id)->title, '携带与记录体同源快照的更新应成功落库');
        $this->assertSame('C-agent', $updated['record']['title']);
    }

    public function test_list_projection_without_primary_key_omits_snapshot(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $listName = $slug.'_list';

        $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $this->actingAs($this->actor(), 'web');

        WritableTestResource::$projectionOverride = 'no_key';

        try {
            $listed = $this->invokeExecute($this->toolByName($listName), new McpRequest([]));
        } finally {
            WritableTestResource::$projectionOverride = null;
        }

        $row = collect($listed['records'])->first();
        $this->assertNotNull($row);
        $this->assertSame('public-title', $row['title']);
        $this->assertArrayNotHasKey('id', $row, '未投影主键则不应输出 id');
        $this->assertArrayNotHasKey('snapshot', $row, '投影未含主键时无法可靠重载，必须 fail-closed 不输出快照');
    }

    public function test_scope_projection_snapshot_matches_full_record_and_supports_update(): void
    {
        $slug = ResourceToolRegistry::toolNamePrefix(WritableTestResource::class);
        $getName = $slug.'_get';
        $updateName = $slug.'_update';

        $user = $this->actor();
        $token = $user->createToken('race-scope', ['read', 'write', 'tool:'.$getName, 'tool:'.$updateName])->plainTextToken;

        $record = $this->makeRecord(['title' => 'named update', 'status' => 'draft']);
        $id = (int) $record->getKey();

        WritableTestResource::$projectionOverride = 'scope';

        try {
            $got = $this->decodedMcp($token, $getName, ['id' => $id]);
            $this->assertSame('public-title', $got['record']['title']);
            $this->assertSame(
                RecordSnapshot::for(WritableItem::query()->findOrFail($id)),
                $got['snapshot'],
                'scope 投影下 get 快照必须等于完整记录快照'
            );

            $updated = $this->decodedMcp($token, $updateName, [
                'id' => $id,
                'title' => 'agent-updated',
                'expected_snapshot' => $got['snapshot'],
            ]);
            $this->assertSame('agent-updated', WritableItem::query()->findOrFail($id)->title, '携带 scope 快照的更新必须成功落库');
            $this->assertSame('public-title', $updated['record']['title'], '写后输出仍须保持脱敏投影');
        } finally {
            WritableTestResource::$projectionOverride = null;
        }
    }

    public function test_full_record_snapshot_query_ignores_default_with_count(): void
    {
        // 前置说明：newQueryWithoutScopes() 会带模型默认 $with/$withCount，
        // 默认关联计数（{rel}_count）会混入 attributes 污染快照哈希。
        $withCountModel = new class extends WritableItem
        {
            protected $table = 'writable_items';

            protected $withCount = ['category'];
        };

        $legacySql = strtolower($withCountModel->newQueryWithoutScopes()->toSql());
        $this->assertStringContainsString('count(', $legacySql, '前置说明：newQueryWithoutScopes 会带默认 withCount 聚合子查询');

        // 快照重载改用 newModelQuery()（无全局作用域、无 $with、无 $withCount）→ 纯主表记录。
        $pureSql = strtolower($withCountModel->newModelQuery()->setEagerLoads([])->toSql());
        $this->assertStringNotContainsString('count(', $pureSql, '快照重载必须用 newModelQuery，不得携带默认 withCount');
        $this->assertStringNotContainsString('category_count', $pureSql);
    }

}
