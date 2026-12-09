<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\SanctumServiceProvider;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Support\AgentTokens;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolOptions;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\HiddenKeyTestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\StringableValueTestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\HardeningPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\BrokenPageHiddenColumnTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\CollisionPrefixTestResourceA;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\CollisionPrefixTestResourceB;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\HiddenKeyTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\PageHiddenColumnTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\SameSlugTestResourceA;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\SameSlugTestResourceB;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\StringableValueTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\ThrowingPagesHiddenColumnTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\UnresolvablePageHiddenColumnTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * 第五轮（最终硬化轮）回归：默认列复用页面最终表格、主键与 Stringable 叶值收敛、面板内同 slug 工具名唯一。
 */
final class ResourceToolsHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return array_map(static fn (string $provider): string => $provider === AdminPanelProvider::class
            ? HardeningPanelProvider::class : $provider, [...parent::getPackageProviders($app), SanctumServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.tool_log.enabled', false);

        $app['config']->set('cmf-agent.resource_tools', [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-tools-hardening',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-hardening/tool-name-bindings.json',
            'resources' => [],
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

    /**
     * @param  array<class-string, array<string, mixed>>  $resources
     */
    private function setResources(array $resources): void
    {
        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-tools-hardening',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-tools-hardening/tool-name-bindings.json',
            'resources' => $resources,
        ]]);
        ResourceToolRegistry::flush();
    }

    public function test_default_columns_skip_columns_hidden_by_list_page_table_override(): void
    {
        $this->setResources([PageHiddenColumnTestResource::class => ['tools' => ['list', 'get']]]);

        $columns = ResourceToolOptions::fromArray([])->columnsFor(PageHiddenColumnTestResource::class);

        $this->assertArrayHasKey('name', $columns, '列表页未隐藏的列应保留');
        $this->assertArrayNotHasKey('email', $columns, '列表页在 table() 里隐藏的列不得被默认列返回');
        $this->assertArrayHasKey('id', $columns, '非敏感主键仍应作为确定列保留');
    }

    public function test_declared_list_page_without_final_table_never_falls_back_to_resource_columns(): void
    {
        $this->setResources([BrokenPageHiddenColumnTestResource::class => ['tools' => ['list', 'get']]]);

        $columns = ResourceToolOptions::fromArray([])->columnsFor(BrokenPageHiddenColumnTestResource::class);

        // 已声明列表页却拿不到最终 Table：绝不回退资源级 configureTable()，资源级 name/email 均不得出现。
        $this->assertArrayNotHasKey('name', $columns, '取不到页面最终表格时，资源级字段不得回退进默认列');
        $this->assertArrayNotHasKey('email', $columns, '取不到页面最终表格时，资源级字段不得回退进默认列');
        // 仅保留经敏感检查的主键。
        $this->assertSame(['id'], array_keys($columns), '页面表格初始化失败时默认列应仅剩经敏感检查的主键');
    }

    public function test_unresolvable_list_page_declaration_never_falls_back_to_resource_columns(): void
    {
        // 情形 1：index 页已声明，但页面类无法加载。
        $this->setResources([UnresolvablePageHiddenColumnTestResource::class => ['tools' => ['list', 'get']]]);
        $columns = ResourceToolOptions::fromArray([])->columnsFor(UnresolvablePageHiddenColumnTestResource::class);
        $this->assertArrayNotHasKey('name', $columns, '页面类无法加载时不得回退资源级字段');
        $this->assertArrayNotHasKey('email', $columns, '页面类无法加载时不得回退资源级字段');
        $this->assertSame(['id'], array_keys($columns), '只能保留经敏感检查的主键');

        // 情形 2：getPages() 直接抛异常（无法判定是否声明了列表页）。
        $this->setResources([ThrowingPagesHiddenColumnTestResource::class => ['tools' => ['list', 'get']]]);
        $columns2 = ResourceToolOptions::fromArray([])->columnsFor(ThrowingPagesHiddenColumnTestResource::class);
        $this->assertArrayNotHasKey('name', $columns2, 'getPages() 抛异常时不得回退资源级字段');
        $this->assertArrayNotHasKey('email', $columns2, 'getPages() 抛异常时不得回退资源级字段');
        $this->assertSame(['id'], array_keys($columns2), '无法判定列表页时只能保留经敏感检查的主键');
    }

    public function test_hidden_custom_primary_key_is_not_serialized(): void
    {
        $this->setResources([HiddenKeyTestResource::class => ['tools' => ['list', 'get']]]);
        $this->actingAs($this->makeUser(), 'web');

        $record = HiddenKeyTestUser::query()->create([
            'name' => 'Key Holder',
            'email' => 'key@example.test',
        ]);

        $tool = $this->toolByName(ResourceToolRegistry::toolNamePrefix(HiddenKeyTestResource::class).'_get');

        $method = new ReflectionMethod($tool, 'serialize');
        $method->setAccessible(true);
        $row = $method->invoke($tool, $record->fresh());

        $this->assertSame('Key Holder', $row['name']);
        $this->assertArrayNotHasKey('legacy_secret', $row, '隐藏的自定义主键不得被序列化');
    }

    public function test_mcp_get_does_not_leak_hidden_custom_primary_key(): void
    {
        $this->setResources([HiddenKeyTestResource::class => ['tools' => ['list', 'get'], 'allowed_filters' => ['name']]]);

        Agents::useTools(AgentPlugin::toolClasses(Filament::getPanel('admin')));

        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;

        $record = HiddenKeyTestUser::query()->create([
            'name' => 'Key Holder',
            'email' => 'key@example.test',
        ]);
        $keyValue = (string) $record->legacy_secret;
        $this->assertNotSame('', $keyValue);

        $slug = ResourceToolRegistry::toolNamePrefix(HiddenKeyTestResource::class);
        $response = $this->callMcpTool($token, $slug.'_get', ['id' => (int) $record->legacy_secret])
            ->assertOk()->assertJsonPath('result.isError', false);

        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $recordArr = $payload['record'];

        $this->assertSame('Key Holder', $recordArr['name']);
        $this->assertArrayNotHasKey('legacy_secret', $recordArr);
        $this->assertStringNotContainsString($keyValue, (string) $response->json('result.content.0.text'));
    }

    public function test_stringable_accessor_value_object_is_not_serialized(): void
    {
        $this->setResources([StringableValueTestResource::class => ['tools' => ['list', 'get']]]);
        $this->actingAs($this->makeUser(), 'web');

        $record = StringableValueTestUser::query()->create([
            'name' => 'Stringy',
            'payload' => 'TOP_SECRET_PAYLOAD',
        ]);

        $tool = $this->toolByName(ResourceToolRegistry::toolNamePrefix(StringableValueTestResource::class).'_get');

        $method = new ReflectionMethod($tool, 'serialize');
        $method->setAccessible(true);
        $row = $method->invoke($tool, $record->fresh());

        $this->assertSame('Stringy', $row['name']);
        $this->assertArrayNotHasKey('payload', $row, 'Stringable 值对象不得被 __toString() 整块序列化');
    }

    public function test_mcp_get_does_not_leak_stringable_value_object(): void
    {
        $this->setResources([StringableValueTestResource::class => ['tools' => ['list', 'get'], 'allowed_filters' => ['name']]]);

        Agents::useTools(AgentPlugin::toolClasses(Filament::getPanel('admin')));

        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;

        $record = StringableValueTestUser::query()->create([
            'name' => 'Stringy',
            'payload' => 'TOP_SECRET_PAYLOAD',
        ]);

        $slug = ResourceToolRegistry::toolNamePrefix(StringableValueTestResource::class);
        $response = $this->callMcpTool($token, $slug.'_get', ['id' => (int) $record->getKey()])
            ->assertOk()->assertJsonPath('result.isError', false);

        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('payload', $payload['record']);
        $this->assertStringNotContainsString('LEAK_SECRET', (string) $response->json('result.content.0.text'));
        $this->assertStringNotContainsString('TOP_SECRET_PAYLOAD', (string) $response->json('result.content.0.text'));
    }

    public function test_same_slug_panel_resources_get_unique_tool_names(): void
    {
        $this->setResources([
            SameSlugTestResourceA::class => ['tools' => ['list', 'get']],
            SameSlugTestResourceB::class => ['tools' => ['list', 'get']],
        ]);

        $panel = Filament::getPanel('admin');
        $names = array_map(static fn (string $class): string => app($class)->name(), AgentPlugin::toolClasses($panel));

        $this->assertCount(4, $names);
        $this->assertSame(array_values(array_unique($names)), $names, '两个面板内同 slug 资源不得产生同名工具');

        // 两个资源可读 slug 相同，但工具名前缀带上由资源类派生的稳定哈希，因此必然唯一。
        $this->assertSame(
            ResourceToolRegistry::slugFor(SameSlugTestResourceA::class),
            ResourceToolRegistry::slugFor(SameSlugTestResourceB::class),
            '测试前提：两个资源的基础 slug 相同',
        );
        $prefixA = ResourceToolRegistry::toolNamePrefix(SameSlugTestResourceA::class);
        $prefixB = ResourceToolRegistry::toolNamePrefix(SameSlugTestResourceB::class);
        $this->assertNotSame($prefixA, $prefixB, '同 slug 资源的稳定前缀必须不同');

        $this->assertContains($prefixA.'_list', $names);
        $this->assertContains($prefixA.'_get', $names);
        $this->assertContains($prefixB.'_list', $names);
        $this->assertContains($prefixB.'_get', $names);
    }

    public function test_same_slug_resources_mcp_list_and_agent_access_names_are_consistent(): void
    {
        $this->setResources([
            SameSlugTestResourceA::class => ['tools' => ['list', 'get']],
            SameSlugTestResourceB::class => ['tools' => ['list', 'get']],
        ]);

        $panel = Filament::getPanel('admin');
        Agents::useTools(AgentPlugin::toolClasses($panel));

        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;

        $this->actingAs($actor, 'web');
        $availableNames = array_keys(AgentTokens::availableTools());
        $this->assertCount(4, $availableNames);
        $this->assertSame(array_values(array_unique($availableNames)), $availableNames, 'AgentAccess 名称映射不得有歧义');

        $mcpNames = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
        $this->assertCount(4, $mcpNames);
        $this->assertSame(array_values(array_unique($mcpNames)), $mcpNames, '/mcp tools/list 不得有重名');

        sort($availableNames);
        sort($mcpNames);
        $this->assertSame($availableNames, $mcpNames, '令牌页可用工具须与 /mcp tools/list 完全一致');
    }

    public function test_tool_name_authorization_stays_bound_to_resource_across_whitelist_changes(): void
    {
        $prefixA = ResourceToolRegistry::toolNamePrefix(SameSlugTestResourceA::class);
        $prefixB = ResourceToolRegistry::toolNamePrefix(SameSlugTestResourceB::class);

        $this->assertNotSame($prefixA, $prefixB, '不同资源必须得到不同的稳定工具名前缀');
        $this->assertSame(
            ResourceToolRegistry::slugFor(SameSlugTestResourceA::class),
            ResourceToolRegistry::slugFor(SameSlugTestResourceB::class),
            '测试前提：两个资源基础 slug 相同（差异只能来自资源类哈希）',
        );

        // 顺序 1：A 在前
        $this->setResources([
            SameSlugTestResourceA::class => ['tools' => ['list', 'get']],
            SameSlugTestResourceB::class => ['tools' => ['list', 'get']],
        ]);
        $before = $this->toolNamesByResource(new ResourceToolRegistry);
        $this->assertContains($prefixA.'_list', $before[SameSlugTestResourceA::class]);
        $this->assertContains($prefixA.'_get', $before[SameSlugTestResourceA::class]);
        $this->assertContains($prefixB.'_list', $before[SameSlugTestResourceB::class]);
        $this->assertContains($prefixB.'_get', $before[SameSlugTestResourceB::class]);

        // 顺序 2：交换顺序 —— 名称集合必须完全不变
        $this->setResources([
            SameSlugTestResourceB::class => ['tools' => ['list', 'get']],
            SameSlugTestResourceA::class => ['tools' => ['list', 'get']],
        ]);
        $swapped = $this->toolNamesByResource(new ResourceToolRegistry);
        $this->assertSame($before[SameSlugTestResourceA::class], $swapped[SameSlugTestResourceA::class], '换序后 A 的工具名集合不得变化');
        $this->assertSame($before[SameSlugTestResourceB::class], $swapped[SameSlugTestResourceB::class], '换序后 B 的工具名集合不得变化');

        // 顺序 3：删除 A —— 旧令牌 tool:prefixA_* 必须明确失效（名称消失），绝不能被分配给 B
        $this->setResources([
            SameSlugTestResourceB::class => ['tools' => ['list', 'get']],
        ]);
        $after = $this->toolNamesByResource(new ResourceToolRegistry);
        $this->assertArrayNotHasKey(SameSlugTestResourceA::class, $after);
        $this->assertSame($before[SameSlugTestResourceB::class], $after[SameSlugTestResourceB::class], '删除 A 后 B 的工具名集合不得改变');
        $flat = array_merge(...array_values($after));
        $this->assertNotContains($prefixA.'_list', $flat, 'A 的旧工具名必须消失，绝不能被分配给 B');
        $this->assertNotContains($prefixA.'_get', $flat, 'A 的旧工具名必须消失，绝不能被分配给 B');
    }

    public function test_ambiguous_tool_name_prefixes_are_rejected_and_never_reassigned(): void
    {
        // 纯逻辑：两个不同资源类得到相同前缀 → 整组判为歧义，均不保留。
        $partition = ResourceToolRegistry::partitionAmbiguousPrefixes([
            CollisionPrefixTestResourceA::class => 'dup-prefix',
            CollisionPrefixTestResourceB::class => 'dup-prefix',
        ]);
        $this->assertSame([], $partition['kept'], '相同前缀的不同资源都不得被保留');
        $this->assertArrayHasKey('dup-prefix', $partition['ambiguous']);
        $this->assertEqualsCanonicalizing(
            [CollisionPrefixTestResourceA::class, CollisionPrefixTestResourceB::class],
            $partition['ambiguous']['dup-prefix'],
        );

        // 使用独立缓存目录，避免与其它用例共享的生成类文件互相污染（类文件按 resource|kind 缓存）。
        $cache = sys_get_temp_dir().'/cmf-agent-tools-collision-'.str_replace('.', '', uniqid('', true));
        ResourceToolRegistry::forgetNameBindings($cache);
        $apply = function (array $resources) use ($cache): void {
            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $cache,
                'binding_path' => $cache.'/tool-name-bindings.json',
                'resources' => $resources,
            ]]);
            ResourceToolRegistry::flush();
        };

        try {
            // 阶段 1：仅 A 在册（强制同前缀）——A 正常注册为 dup-prefix_list/_get。
            $apply([CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]]);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

            $panel = Filament::getPanel('admin');
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $actor = $this->actor();
            $token = $actor->createToken('Read', ['read'])->plainTextToken;
            $this->actingAs($actor, 'web');

            $phase1 = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
            $this->assertContains('dup-prefix_list', $phase1);
            $this->assertContains('dup-prefix_get', $phase1);

            // 阶段 2：加入 B（与 A 强制同前缀）——必须整组拒绝，旧令牌的 dup-prefix_* 彻底消失。
            $apply([
                CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']],
                CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']],
            ]);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $phase2 = $this->mcpToolNames($this->listMcpTools($token)->assertOk());
            $this->assertNotContains('dup-prefix_list', $phase2, '歧义前缀不得继续暴露同名工具');
            $this->assertNotContains('dup-prefix_get', $phase2, '歧义前缀不得继续暴露同名工具');

            // 真实 /mcp 入口：旧令牌用该名调用必须失败，绝不会落到另一个资源（B）。
            $call = $this->callMcpTool($token, 'dup-prefix_list', []);
            $this->assertContains($call->status(), [200, 400, 404], '旧令牌调用歧义工具名必须被拒绝');
            $failed = ($call->json('result.isError') === true) || ($call->json('error') !== null);
            $this->assertTrue($failed, '旧令牌调用歧义工具名必须失败，绝不能被转给另一资源');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings($cache);
        }
    }

    public function test_tool_name_binding_is_persistent_across_whitelist_config_switch(): void
    {
        // 第八轮·跨配置持久绑定：名称一旦绑定到某资源类，跨任意白名单配置都只属于它。
        // 用带 tool:{name} 的旧令牌做真实 /mcp 回归：仅 A → 切到仅 B（同前缀）→ A 回来。
        $cache = sys_get_temp_dir().'/cmf-agent-tools-xconfig-'.str_replace('.', '', uniqid('', true));
        ResourceToolRegistry::forgetNameBindings($cache);

        $apply = function (array $resources) use ($cache): void {
            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $cache,
                'binding_path' => $cache.'/tool-name-bindings.json',
                'resources' => $resources,
            ]]);
            // 注意：不调用 flush()，否则会清掉跨配置应保留的持久绑定。
        };

        $listTools = [CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]];
        $getTools = [CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']]];

        try {
            $panel = Filament::getPanel('admin');

            // 阶段 1：仅 A 在册（强制前缀 dup-prefix），旧令牌成功调用 A。
            $apply($listTools);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $actor = $this->actor();
            $oldToken = $actor->createToken('Old', ['read', 'tool:dup-prefix_list', 'tool:dup-prefix_get'])->plainTextToken;
            $this->actingAs($actor, 'web');

            $phase1 = $this->mcpToolNames($this->listMcpTools($oldToken)->assertOk());
            $this->assertContains('dup-prefix_list', $phase1);
            $this->callMcpTool($oldToken, 'dup-prefix_list', [])
                ->assertOk()->assertJsonPath('result.isError', false);

            // 阶段 2：切到“仅 B”（与 A 同前缀/同计算名）——B 不得占用 A 的旧名，旧令牌调用必须失败。
            $apply($getTools);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $phase2 = $this->mcpToolNames($this->listMcpTools($oldToken)->assertOk());
            $this->assertNotContains('dup-prefix_list', $phase2, 'B 不得占用已绑定给 A 的旧名称');
            $this->assertNotContains('dup-prefix_get', $phase2, 'B 不得占用已绑定给 A 的旧名称');
            $this->callMcpTool($oldToken, 'dup-prefix_list', [])->assertStatus(400);

            // 阶段 3：A 重新回来——持久绑定仍在，旧令牌用旧名仍可成功调用原资源。
            $apply($listTools);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $phase3 = $this->mcpToolNames($this->listMcpTools($oldToken)->assertOk());
            $this->assertContains('dup-prefix_list', $phase3, 'A 回来后应复用其持久绑定的旧名称');
            $this->callMcpTool($oldToken, 'dup-prefix_list', [])
                ->assertOk()->assertJsonPath('result.isError', false);

            // 阶段 4：同一白名单 A、B 同时存在（同前缀）→ 整组歧义拒绝，原有行为仍成立。
            $apply([
                CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']],
                CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']],
            ]);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $phase4 = $this->mcpToolNames($this->listMcpTools($oldToken)->assertOk());
            $this->assertNotContains('dup-prefix_list', $phase4, '同白名单前缀歧义必须整组拒绝');
            $this->assertNotContains('dup-prefix_get', $phase4, '同白名单前缀歧义必须整组拒绝');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings($cache);
        }
    }

    // =====================================================================
    // 第九轮：工具名持久绑定的可靠性加固（fail-closed 读取 + 原子提交 + 与缓存分离）
    // =====================================================================

    public function test_corrupted_binding_file_fails_closed_and_never_reassigns(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-corrupt-'.bin2hex(random_bytes(5));
        $cache = $base.'/cache';
        $binding = $base.'/persist/tool-name-bindings.json';
        @mkdir(dirname($binding), 0775, true);
        // 伪造“曾被 A 绑定但内容损坏”的绑定文件：读取必须 fail-closed，绝不当作空映射。
        file_put_contents($binding, '{"dup-prefix_list": ');

        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => $cache,
            'binding_path' => $binding,
            'resources' => [CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']]],
        ]]);
        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        try {
            $names = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry)->toolClasses());
            $this->assertNotContains('dup-prefix_list', $names, '损坏的绑定文件必须 fail-closed，绝不把旧名转派给 B');
            $this->assertNotContains('dup-prefix_get', $names, '损坏的绑定文件必须 fail-closed，绝不把旧名转派给 B');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings(dirname($binding));
        }
    }

    public function test_empty_and_structurally_invalid_binding_files_fail_closed(): void
    {
        $samples = [
            'empty' => '',
            'empty-array' => '[]',
            'non-string-value' => '{"dup-prefix_list": 123}',
            'scalar' => '42',
        ];

        foreach ($samples as $label => $content) {
            $base = sys_get_temp_dir().'/cmf-agent-bind-bad-'.bin2hex(random_bytes(4));
            $cache = $base.'/cache';
            $binding = $base.'/persist/tool-name-bindings.json';
            @mkdir(dirname($binding), 0775, true);
            file_put_contents($binding, $content);

            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $cache,
                'binding_path' => $binding,
                'resources' => [CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']]],
            ]]);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

            try {
                $names = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry)->toolClasses());
                $this->assertNotContains('dup-prefix_list', $names, "绑定文件非法（{$label}）必须 fail-closed，拒绝分配");
                $this->assertNotContains('dup-prefix_get', $names, "绑定文件非法（{$label}）必须 fail-closed，拒绝分配");
            } finally {
                ResourceToolRegistry::$prefixResolver = null;
                ResourceToolRegistry::forgetNameBindings(dirname($binding));
            }
        }
    }

    public function test_unwritable_binding_location_fails_closed(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-nowrite-'.bin2hex(random_bytes(5));
        @mkdir($base, 0775, true);
        $blocker = $base.'/blocked';
        file_put_contents($blocker, 'x'); // 占位为普通文件，使 blocked 目录无法创建
        $cache = $base.'/cache';
        $binding = $blocker.'/tool-name-bindings.json';

        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => $cache,
            'binding_path' => $binding,
            'resources' => [CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']]],
        ]]);
        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        try {
            $names = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry)->toolClasses());
            $this->assertNotContains('dup-prefix_list', $names, '绑定目录不可创建时必须 fail-closed');
            $this->assertNotContains('dup-prefix_get', $names, '绑定目录不可创建时必须 fail-closed');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            @unlink($blocker);
        }
    }

    public function test_cache_cleanup_and_flush_do_not_delete_binding_or_reassign(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-cleanup-'.bin2hex(random_bytes(5));
        $cache = $base.'/cache';
        $binding = $base.'/persist/tool-name-bindings.json';
        @mkdir(dirname($binding), 0775, true);
        ResourceToolRegistry::forgetNameBindings(dirname($binding));

        $apply = function (array $resources) use ($cache, $binding): void {
            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $cache,
                'binding_path' => $binding,
                'resources' => $resources,
            ]]);
        };

        try {
            $panel = Filament::getPanel('admin');

            // 阶段 1：仅 A，持久绑定 dup-prefix_* → A，旧令牌可调用。
            $apply([CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]]);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $actor = $this->actor();
            $oldToken = $actor->createToken('Old', ['read', 'tool:dup-prefix_list', 'tool:dup-prefix_get'])->plainTextToken;
            $this->actingAs($actor, 'web');

            $this->assertContains('dup-prefix_list', $this->mcpToolNames($this->listMcpTools($oldToken)->assertOk()));
            $this->callMcpTool($oldToken, 'dup-prefix_list', [])->assertOk()->assertJsonPath('result.isError', false);
            $this->assertFileExists($binding, '绑定文件应已落盘');

            // 模拟“普通缓存清理”：删除生成类缓存目录 + 调用 flush()（只清进程内缓存）。
            $this->removeDirectory($cache);
            ResourceToolRegistry::flush();
            $this->assertFileExists($binding, '普通缓存清理与 flush() 不得删除持久绑定文件');

            // 阶段 2：切到仅 B（同前缀同计算名）——缓存清理后旧名仍绑定 A，B 不得占用，旧令牌调用失败。
            $apply([CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']]]);
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
            Agents::useTools(AgentPlugin::toolClasses($panel));

            $this->assertNotContains('dup-prefix_list', $this->mcpToolNames($this->listMcpTools($oldToken)->assertOk()), '缓存清理后旧名仍绑定 A，B 不得占用');
            $this->callMcpTool($oldToken, 'dup-prefix_list', [])->assertStatus(400);
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings(dirname($binding));
            $this->removeDirectory($base);
        }
    }

    // =====================================================================
    // 第十轮：绑定写入 rename 后同步父目录（目录项持久化）+ fail-closed + 可注入 fsync 接缝
    // =====================================================================

    public function test_directory_fsync_invoked_after_rename_and_registers(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-fsync-ok-'.bin2hex(random_bytes(5));
        $cache = $base.'/cache';
        $binding = $base.'/persist/tool-name-bindings.json';
        @mkdir(dirname($binding), 0775, true);
        ResourceToolRegistry::forgetNameBindings(dirname($binding));

        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => $cache,
            'binding_path' => $binding,
            'resources' => [CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]],
        ]]);
        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        $fsyncedDirs = [];
        $registry = new ResourceToolRegistry(
            directoryFsync: function (string $dir) use (&$fsyncedDirs): bool {
                $fsyncedDirs[] = $dir;

                return true;
            },
        );

        try {
            $names = array_map(static fn (string $c): string => app($c)->name(), $registry->toolClasses());
            $this->assertContains('dup-prefix_list', $names, '目录 fsync 正常时 A 的列表工具应注册');
            $this->assertContains('dup-prefix_get', $names, '目录 fsync 正常时 A 的详情工具应注册');
            $this->assertFileExists($binding, '原子提交后绑定文件应已落盘');
            $this->assertContains(dirname($binding), $fsyncedDirs, 'rename 后必须对绑定文件所在目录执行 fsync');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings(dirname($binding));
            $this->removeDirectory($base);
        }
    }

    public function test_directory_fsync_failure_fails_closed_and_never_publishes_or_reassigns(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-fsync-fail-'.bin2hex(random_bytes(5));
        $cache = $base.'/cache';
        $binding = $base.'/persist/tool-name-bindings.json';
        @mkdir(dirname($binding), 0775, true);
        ResourceToolRegistry::forgetNameBindings(dirname($binding));

        $apply = function (array $resources) use ($cache, $binding): void {
            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $cache,
                'binding_path' => $binding,
                'resources' => $resources,
            ]]);
        };

        $failing = static fn (string $d): bool => false;
        $ok = static fn (string $d): bool => true;

        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        try {
            // 阶段 1：A 首次认领，但目录 fsync 失败 → fail-closed，工具不发布。
            $apply([CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]]);
            $namesA = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $failing))->toolClasses());
            $this->assertNotContains('dup-prefix_list', $namesA, '目录 fsync 失败时必须 fail-closed，A 的工具不得发布');
            $this->assertNotContains('dup-prefix_get', $namesA, '目录 fsync 失败时必须 fail-closed，A 的工具不得发布');

            // 模拟掉电回滚：即便绑定目录项在磁盘上未持久化（文件“消失”），写入侧目录 fsync 仍失败时，
            // 同名资源 B 也不得占用该名称（无法确认持久化 → 拒绝注册，绝不转派旧名给 B）。
            @unlink($binding);
            $apply([CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']]]);
            $namesB = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $failing))->toolClasses());
            $this->assertNotContains('dup-prefix_list', $namesB, '目录 fsync 失败时即使看似空映射也必须 fail-closed，不得把名称分配给 B');
            $this->assertNotContains('dup-prefix_get', $namesB, '目录 fsync 失败时即使看似空映射也必须 fail-closed，不得把名称分配给 B');

            // 阶段 2：恢复可用 fsync 后 A 才能正常发布（证明前面的拒绝源自目录持久化失败，而非其它偶发）。
            @unlink($binding);
            $apply([CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]]);
            $namesA2 = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $ok))->toolClasses());
            $this->assertContains('dup-prefix_list', $namesA2, '目录 fsync 恢复后 A 应正常注册');
            $this->assertContains('dup-prefix_get', $namesA2, '目录 fsync 恢复后 A 应正常注册');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings(dirname($binding));
            $this->removeDirectory($base);
        }
    }
    public function test_binding_directory_parent_fsync_retried_after_failure(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-parent-retry-'.bin2hex(random_bytes(5));
        $cache = $base.'/cache';
        $dir = $base.'/persist'; // 绑定目录：本用例只建 $base，$dir 由首次 claim 创建
        $binding = $dir.'/tool-name-bindings.json';
        @mkdir($base, 0775, true);
        ResourceToolRegistry::forgetNameBindings($base);

        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => $cache,
            'binding_path' => $binding,
            'resources' => [CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]],
        ]]);
        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        $parentFsyncCalls = 0;
        $allowParentFsync = false;
        // 上级目录（$base）的目录 fsync：先全部失败，再全部成功；其它目录一律成功。
        $seam = function (string $path) use (&$parentFsyncCalls, &$allowParentFsync, $base): bool {
            if (rtrim($path, '/\\') === rtrim($base, '/\\')) {
                $parentFsyncCalls++;

                return $allowParentFsync;
            }

            return true;
        };

        try {
            // 第一次 claim：上级目录 fsync 失败 → fail-closed，不发布；但绑定目录已被创建。
            $first = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $seam))->toolClasses());
            $this->assertNotContains('dup-prefix_list', $first, '上级目录 fsync 失败时必须 fail-closed，不发布');
            $this->assertNotContains('dup-prefix_get', $first, '上级目录 fsync 失败时必须 fail-closed，不发布');
            $this->assertDirectoryExists($dir, '首次 claim 已创建绑定目录（用于验证重试不得跳过上级 fsync）');
            $callsAfterFirst = $parentFsyncCalls;
            $this->assertGreaterThan(0, $callsAfterFirst, '首次必须对上级目录执行 fsync');

            // 第二次 claim：目录已存在，仍必须再次 fsync 上级目录并确认后才发布（不得 is_dir 短路跳过）。
            $allowParentFsync = true;
            $second = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $seam))->toolClasses());
            $this->assertContains('dup-prefix_list', $second, '上级目录 fsync 恢复后 A 的列表工具应注册');
            $this->assertContains('dup-prefix_get', $second, '上级目录 fsync 恢复后 A 的详情工具应注册');
            $this->assertGreaterThan($callsAfterFirst, $parentFsyncCalls, '目录已存在时第二次 claim 仍必须再次 fsync 上级目录（不得短路跳过）');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings($base);
            $this->removeDirectory($base);
        }
    }

    public function test_binding_directory_parent_fsync_persistent_failure_never_publishes(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-parent-dead-'.bin2hex(random_bytes(5));
        $cache = $base.'/cache';
        $dir = $base.'/persist';
        $binding = $dir.'/tool-name-bindings.json';
        @mkdir($base, 0775, true);
        ResourceToolRegistry::forgetNameBindings($base);

        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => $cache,
            'binding_path' => $binding,
            'resources' => [CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]],
        ]]);
        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        // 上级目录 fsync 持续失败；其它目录成功。
        $seam = static fn (string $path): bool => rtrim($path, '/\\') !== rtrim($base, '/\\');

        try {
            foreach ([1, 2] as $attempt) {
                $names = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $seam))->toolClasses());
                $this->assertNotContains('dup-prefix_list', $names, "第 {$attempt} 次：上级目录 fsync 持续失败必须始终拒绝发布");
                $this->assertNotContains('dup-prefix_get', $names, "第 {$attempt} 次：上级目录 fsync 持续失败必须始终拒绝发布");
            }

            $this->assertDirectoryExists($dir, '即便目录已建，上级目录项未确认持久化时也始终不得发布');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings($base);
            $this->removeDirectory($base);
        }
    }
    public function test_binding_parent_fsync_goes_beyond_recursively_created_storage(): void
    {
        $base = sys_get_temp_dir().'/cmf-agent-bind-storage-'.bin2hex(random_bytes(5));
        $storage = $base.'/storage'; // 尚不存在，将由本次递归 mkdir 新建
        $cache = $base.'/cache';
        $dir = $storage.'/app/cmf-agent';
        $binding = $dir.'/tool-name-bindings.json';
        @mkdir($base, 0775, true);
        ResourceToolRegistry::forgetNameBindings($base);

        $originalStorage = $this->app->storagePath();
        $this->app->useStoragePath($storage);

        config(['cmf-agent.resource_tools' => [
            'enabled' => true,
            'cache_path' => $cache,
            'binding_path' => $binding,
            'resources' => [CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']]],
        ]]);
        ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';

        $baseFsyncCalls = 0;
        $allowBase = false;
        $baseNorm = rtrim($base, '/\\');
        // 只拦 <base> 的目录 fsync：先失败后成功；其它目录（storage/app 等）一律成功。
        $seam = function (string $path) use (&$baseFsyncCalls, &$allowBase, $baseNorm): bool {
            if (rtrim($path, '/\\') === $baseNorm) {
                $baseFsyncCalls++;

                return $allowBase;
            }

            return true;
        };

        try {
            // 首次：<base> fsync 失败 → 必须已上溯同步到 <base>（而不是停在刚建的 storage 就成功），拒绝发布。
            $first = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $seam))->toolClasses());
            $this->assertNotContains('dup-prefix_list', $first, '<base> 目录 fsync 失败时必须拒绝发布');
            $this->assertNotContains('dup-prefix_get', $first, '<base> 目录 fsync 失败时必须拒绝发布');
            $this->assertGreaterThan(0, $baseFsyncCalls, '必须上溯同步到 <base>，不能把刚递归创建的 storage 当作已持久化根');
            $this->assertDirectoryExists($dir, 'storage/app/cmf-agent 已被递归创建');

            // 第二次：<base> fsync 恢复成功 → 能注册；且仍必须再次对 <base> 同步（不得因目录已存在而跳过父项）。
            $allowBase = true;
            $second = array_map(static fn (string $c): string => app($c)->name(), (new ResourceToolRegistry(directoryFsync: $seam))->toolClasses());
            $this->assertContains('dup-prefix_list', $second, '<base> fsync 恢复后 A 的列表工具应注册');
            $this->assertContains('dup-prefix_get', $second, '<base> fsync 恢复后 A 的详情工具应注册');
            $this->assertGreaterThan(1, $baseFsyncCalls, '重试仍必须再次对 <base> 执行 fsync，不得跳过父项');
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            $this->app->useStoragePath($originalStorage);
            ResourceToolRegistry::forgetNameBindings($base);
            $this->removeDirectory($base);
        }
    }
    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }

    /**
     * @return array<class-string, list<string>>
     */
    private function toolNamesByResource(ResourceToolRegistry $registry): array
    {
        $map = [];

        foreach ($registry->toolClasses() as $class) {
            $tool = app($class);
            $map[$tool->resourceClass()][] = $tool->name();
        }

        return $map;
    }

    private function toolByName(string $name): CmfAgentTool
    {
        foreach (AgentPlugin::toolClasses() as $class) {
            $tool = app($class);

            if ($tool->name() === $name) {
                return $tool;
            }
        }

        $this->fail("未找到自动生成的工具：{$name}");
    }

    private function grantGates(): void
    {
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn ($user = null): bool => true);
        Gate::define('viewAny', static fn ($user = null, $model = null): bool => true);
        Gate::define('view', static fn ($user = null, $record = null): bool => true);
    }

    private function makeUser(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Visible actor',
            'email' => 'hardening@example.test',
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }

    private function actor(): TestUser
    {
        $this->grantGates();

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
    // 第六轮：exclude 发现/调用双查 + 显式 tools=[] 不回退
    // ---------------------------------------------------------------------

    public function test_excluded_resource_is_skipped_and_call_time_guarded(): void
    {
        $this->setResources([PageHiddenColumnTestResource::class => ['tools' => ['list', 'get']]]);
        $tools = (new ResourceToolRegistry)->toolClasses();
        $this->assertNotSame([], $tools, '未排除时应生成工具');
        $toolClass = $tools[0];

        // 发现期：配置 exclude 后不再为该资源生成任何工具。
        config(['cmf-agent.resource_tools.exclude' => [PageHiddenColumnTestResource::class]]);
        ResourceToolRegistry::flush();
        $this->assertSame([], (new ResourceToolRegistry)->toolClasses(), 'exclude 命中的资源不得生成工具');

        // 调用期：残留的旧工具实例也必须在入口拒绝（resourceIsExcluded 双查）。
        $this->assertTrue(app($toolClass)->resourceIsExcluded(), '调用期必须识别被排除资源');
    }

    public function test_explicit_empty_tools_generates_nothing_for_that_resource(): void
    {
        $this->setResources([PageHiddenColumnTestResource::class => ['tools' => []]]);

        $this->assertSame([], (new ResourceToolRegistry)->toolClasses(), '显式 tools=[] 不得回退为默认 list,get');
    }


    public function test_excluded_collision_resource_does_not_block_surviving_resource_tools(): void
    {
        $cache = sys_get_temp_dir().'/cmf-agent-tools-exclude-collision-'.str_replace('.', '', uniqid('', true));
        ResourceToolRegistry::forgetNameBindings($cache);
        $apply = function (array $exclude) use ($cache): void {
            config(['cmf-agent.resource_tools' => [
                'enabled' => true,
                'cache_path' => $cache,
                'binding_path' => $cache.'/tool-name-bindings.json',
                'resources' => [
                    CollisionPrefixTestResourceA::class => ['tools' => ['list', 'get']],
                    CollisionPrefixTestResourceB::class => ['tools' => ['list', 'get']],
                ],
                'exclude' => $exclude,
            ]]);
            ResourceToolRegistry::flush();
            ResourceToolRegistry::$prefixResolver = static fn (string $c): string => 'dup-prefix';
        };

        try {
            // A 被排除后不再参与前缀歧义判定，B 必须仍能生成自己的工具。
            $apply([CollisionPrefixTestResourceA::class]);
            $map = $this->toolNamesByResource(new ResourceToolRegistry);

            $this->assertArrayNotHasKey(CollisionPrefixTestResourceA::class, $map);
            $this->assertArrayHasKey(CollisionPrefixTestResourceB::class, $map);
            $this->assertEqualsCanonicalizing(
                ['dup-prefix_list', 'dup-prefix_get'],
                $map[CollisionPrefixTestResourceB::class],
            );
        } finally {
            ResourceToolRegistry::$prefixResolver = null;
            ResourceToolRegistry::forgetNameBindings($cache);
            $this->removeDirectory($cache);
        }
    }

}
