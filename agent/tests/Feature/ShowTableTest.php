<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\Methods\Ping;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\Livewire;
use Packstub\Agents\Ai\ApprovableTool;
use Packstub\Agents\Ai\TurnTool;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Mcp\Tools\DrawChart;
use Packstub\Agents\Mcp\Tools\SearchKnowledgeBase;
use Packstub\Agents\Models\AgentToolCall;
use Packstub\FilamentAgents\Livewire\AgentTable;
use Packstub\FilamentAgents\Mcp\Tools\ShowTable;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AgentTablePanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\CustomAgentServer;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\CustomCmfAgentServer;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\CustomSystemToolServer;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\StandaloneMcpServer;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\BootWriteTool;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionClass;

final class ShowTableTest extends TestCase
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
        $app['config']->set('packstub-agents.tool_log.enabled', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    public function test_native_registration_preserves_read_only_table_protocol_and_resource_scope(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        TestUser::query()->create(['name' => 'Hidden', 'email' => 'hidden@example.test', 'password' => 'test-only', 'abilities' => []]);

        $this->assertContains(ShowTable::class, Agents::toolClasses());
        $this->assertInstanceOf(ShowTable::class, app(ShowTable::class));
        $response = $this->callTable($token)->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['resource' => 'test-users', 'filters' => [], 'title' => 'Users', 'limit' => 1], $payload['table']);
        $this->assertSame(1, $payload['total']);

        Gate::define('viewAny', static fn (): bool => false);
        $this->callTable($token)->assertOk()->assertJsonPath('result.isError', true);
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web');
        Livewire::test(AgentTable::class, ['resource' => 'test-users'])->assertForbidden();
    }

    public function test_automatic_tools_use_the_same_final_list_in_mcp_and_chat(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        Agents::knowledgeBase(using: static fn (): array => []);

        $this->assertContains(SearchKnowledgeBase::class, Agents::optInTools());
        $this->assertSame([DrawChart::class, ShowTable::class, SearchKnowledgeBase::class], Agents::toolClasses());

        // MCP 只注册四个固定入口；业务工具由 cmf_list_tools 实时给出，且与聊天用同一份清单。
        $this->listRegisteredTools($token)->assertOk()->assertJsonCount(4, 'result.tools')
            ->assertJsonPath('result.tools.0.name', 'cmf_authenticate')
            ->assertJsonPath('result.tools.3.name', 'cmf_call_tool');
        $this->assertSame(
            ['draw-chart', 'search-knowledge-base', 'show-table'],
            collect($this->mcpPayload($this->listMcpTools($token)->assertOk())['tools'] ?? [])->pluck('name')->sort()->values()->all(),
        );

        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web');
        $names = collect(app(Assistant::class)->tools())->filter(static fn ($tool): bool => $tool instanceof TurnTool)
            ->map(static fn (TurnTool $tool): string => $tool->name())->values()->all();
        $this->assertSame(['draw-chart', 'show-table', 'search-knowledge-base'], $names);
    }

    public function test_custom_mcp_server_protects_its_own_tool_list(): void
    {
        $token = $this->actor()->createToken('Read', ['read'])->plainTextToken;
        Agents::useTools([DrawChart::class]);
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';
        config(['cmf-agent.test_table_failure' => true]);

        // 应用自己挂载的服务器不受四个固定入口影响，仍按自己的清单暴露业务工具。
        $this->callRegisteredTool($token, 'show-table', ['table' => 'test-users', 'title' => 'Users', 'limit' => 1])
            ->assertOk()->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '工具执行失败。');
        $this->assertSame('工具执行失败。', AgentToolCall::query()->where('tool', 'show-table')->sole()->error);
    }

    public function test_custom_server_does_not_apply_the_fixed_entry_point_token_bypass_to_cmf_write_tools(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        Agents::useTools([WritingTestTool::class]);
        Mcp::web('/custom-cmf-mcp', CustomCmfAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-cmf-mcp';

        $names = collect($this->listRegisteredTools($token)->assertOk()->json('result.tools'))->pluck('name')->all();
        $this->assertNotContains('writing_test_tool', $names);
        $this->callRegisteredTool($token, 'writing_test_tool')->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [writing_test_tool] not found.');
        $this->assertSame('Visible actor', $actor->fresh()->name);
    }

    public function test_custom_server_exposing_cmf_call_tool_cannot_bypass_the_fixed_entry_point_token_guard(): void
    {
        $actor = $this->actor();
        $readToken = $actor->createToken('Read', ['read'])->plainTextToken;
        $writeToken = $actor->createToken('Write', ['write'])->plainTextToken;
        Agents::useTools([WritingTestTool::class]);
        Mcp::web('/custom-system-tool-mcp', CustomSystemToolServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-system-tool-mcp';

        // 自挂 AgentServer 不是固定 CMF 入口：SystemTool 一律不暴露，任何令牌都列不出、调不到。
        foreach ([$readToken, $writeToken] as $token) {
            $names = collect($this->listRegisteredTools($token)->assertOk()->json('result.tools'))->pluck('name')->all();
            $this->assertNotContains('cmf_call_tool', $names);
        }

        $this->callRegisteredTool($readToken, 'cmf_call_tool', [
            'tool_name' => 'writing_test_tool',
            'arguments' => [],
        ])->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [cmf_call_tool] not found.');
        $this->assertSame('Visible actor', $actor->fresh()->name);

        // 固定 CMF 入口保持 cmf_call_tool 原有语义，read 令牌仍按实时角色调用业务工具。
        $this->mcpPath = '/mcp';
        $fixedNames = collect($this->listRegisteredTools($readToken)->assertOk()->json('result.tools'))->pluck('name')->all();
        $this->assertContains('cmf_call_tool', $fixedNames);
        $this->callMcpTool($readToken, 'writing_test_tool', [])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertSame('Updated by tool', $actor->fresh()->name);
    }

    public function test_boot_registered_write_tool_preserves_metadata_and_receives_the_mcp_request(): void
    {
        $actor = $this->actor();
        $readToken = $actor->createToken('Read', ['read'])->plainTextToken;
        $writeToken = $actor->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';

        // 这是应用自己挂载的服务器，不是 CMF 的四个固定入口：vendor 仍按令牌能力过滤非只读工具，
        // 而只读工具不再被 write 令牌挡掉。CMF 入口的实时角色判定见 McpAuthorizationTest 与
        // OAuthAuthorizationManagementTest。
        $readNames = collect($this->listRegisteredTools($readToken)->assertOk()->json('result.tools'))->pluck('name')->all();
        $this->assertSame(['show-table'], $readNames);
        $this->callRegisteredTool($readToken, 'boot-write-tool', ['value' => 'read'])->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [boot-write-tool] not found.');

        $writeNames = collect($this->listRegisteredTools($writeToken)->assertOk()->json('result.tools'))->pluck('name')->all();
        sort($writeNames);
        $this->assertSame(['boot-write-tool', 'show-table'], $writeNames);
        $bootTool = collect($this->listRegisteredTools($writeToken)->json('result.tools'))->firstWhere('name', 'boot-write-tool');
        $this->assertSame('Boot write tool', $bootTool['title']);
        $this->assertTrue($bootTool['annotations']['idempotentHint']);

        Agents::mapToolResultsUsing(static function (array $result, BootWriteTool $tool, McpRequest $request): array {
            return [...$result, 'mapped' => $tool->name(), 'mapped_value' => $request->get('value')];
        });

        $response = $this->callRegisteredTool($writeToken, 'boot-write-tool', ['value' => 'first'])->assertOk()
            ->assertJsonPath('result.isError', false);
        $this->assertSame([
            'value' => 'first', 'injected_value' => 'first', 'mapped' => 'boot-write-tool', 'mapped_value' => 'first',
        ], json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR));

        $response = $this->callRegisteredTool($writeToken, 'boot-write-tool', ['value' => 'second'])->assertOk();
        $this->assertSame('second', json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['injected_value']);
        $this->assertInstanceOf(BootWriteTool::class, app(BootWriteTool::class));
    }

    public function test_boot_registered_tool_hides_untyped_errors_and_keeps_public_errors(): void
    {
        $token = $this->actor()->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';

        $this->callRegisteredTool($token, 'boot-write-tool', ['value' => 'fail'])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '工具执行失败。')
            ->assertDontSee('Private boot tool failure');
        $this->assertSame('工具执行失败。', AgentToolCall::query()->where('tool', 'boot-write-tool')->sole()->error);

        $this->callRegisteredTool($token, 'boot-write-tool', ['value' => 'reject'])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '请刷新记录后重试。');
        $response = $this->callRegisteredTool($token, 'boot-write-tool', ['value' => null])->assertOk()
            ->assertJsonPath('result.isError', true);
        $this->assertStringContainsString('The value field is required.', $response->json('result.content.0.text'));
    }

    public function test_boot_registered_deferred_tool_uses_safe_responses(): void
    {
        $token = $this->actor()->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';
        config(['cmf-agent.test_defer_boot_tool' => true]);
        $resolutions = 0;
        $this->app->resolving(BootWriteTool::class, static function () use (&$resolutions): void {
            $resolutions++;
        });

        $names = collect($this->listRegisteredTools($token)->assertOk()->json('result.tools'))->pluck('name')->all();
        $this->assertContains('execute_tools', $names);
        // 延迟注册的写工具与常驻的只读工具同时可见：可见性只看角色，不看令牌。
        $this->assertContains('show-table', $names);
        $this->assertSame(0, $resolutions);

        $response = $this->callRegisteredTool($token, 'execute_tools', [
            'calls' => [['name' => 'boot-write-tool', 'arguments' => ['value' => 'fail']]],
        ])->assertOk();
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
        $stream = trim($response->streamedContent());
        $this->assertStringStartsWith('data: ', $stream);
        $this->assertStringNotContainsString('Private boot tool failure', $stream);
        $payload = json_decode(substr($stream, strlen('data: ')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($payload['result']['isError']);
        $result = json_decode($payload['result']['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('工具执行失败。', $result['results'][0]['content'][0]['text']);
        $this->assertSame(1, $resolutions);
    }

    #[DataProvider('stockMethodRegistrations')]
    public function test_boot_can_reregister_stock_tool_methods_without_bypassing_protection(array $methods, bool $bindCanonical = false): void
    {
        $actor = $this->actor();
        $readToken = $actor->createToken('Read', ['read'])->plainTextToken;
        $writeToken = $actor->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';
        $this->app->alias(ListTools::class, 'test.stock.mcp.list');
        $this->app->alias(CallTool::class, 'test.stock.mcp.call');
        $this->assertTrue(class_exists(ListTools::class));
        $this->assertTrue(class_exists(CallTool::class));

        if ($bindCanonical) {
            $this->app->bind(ListTools::class, Ping::class);
            $this->app->bind(CallTool::class, Ping::class);
        }

        config(['cmf-agent.test_reregister_stock_methods' => $methods]);
        $this->withHeader('X-Server-Test', 'boot-transport');

        $this->listRegisteredTools($readToken)->assertOk()->assertJsonCount(1, 'result.tools');
        $this->callRegisteredTool($readToken, 'boot-write-tool', ['value' => 'fail'])->assertStatus(400);
        $this->callRegisteredTool($writeToken, 'boot-write-tool', ['value' => 'fail'])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '工具执行失败。')
            ->assertDontSee('Private boot tool failure');
    }

    public static function stockMethodRegistrations(): array
    {
        return [
            'canonical' => [[ListTools::class, CallTool::class]],
            'leading backslash' => [['\\'.ListTools::class, '\\'.CallTool::class]],
            'alternate keys with canonical bindings' => [['\\'.ListTools::class, '\\'.CallTool::class], true],
            'different casing' => [[strtolower(ListTools::class), strtoupper(CallTool::class)]],
            'container aliases' => [['test.stock.mcp.list', 'test.stock.mcp.call']],
        ];
    }

    public function test_custom_binding_of_stock_method_resolves_before_mcp_request_binding(): void
    {
        $token = $this->actor()->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';
        $requestWasBound = null;
        $this->app->singleton(ListTools::class, static function ($app) use (&$requestWasBound): Ping {
            $requestWasBound = $app->bound('mcp.request');

            return new Ping;
        });

        $this->listRegisteredTools($token)->assertOk()->assertJsonMissingPath('result.tools');
        $this->assertFalse($requestWasBound);
    }

    public function test_server_boot_can_replace_the_stock_tool_list_handler(): void
    {
        $token = $this->actor()->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';
        config(['cmf-agent.test_replace_tool_list' => true]);

        $this->listRegisteredTools($token)->assertOk()->assertJsonMissingPath('result.tools');
        $this->callRegisteredTool($token, 'boot-write-tool', ['value' => 'fail'])->assertOk()
            ->assertJsonPath('result.content.0.text', '工具执行失败。');
    }

    public function test_packstub_server_excludes_plain_laravel_tools_without_agent_authorization(): void
    {
        $token = $this->actor()->createToken('Write', ['write'])->plainTextToken;
        Mcp::web('/custom-mcp', CustomAgentServer::class)->middleware(config('packstub-agents.mcp.middleware'));
        $this->mcpPath = '/custom-mcp';

        $names = collect($this->listRegisteredTools($token)->assertOk()->json('result.tools'))->pluck('name')->all();
        // 只有 CMF/Agent 工具注册：普通 Laravel MCP 工具（StandaloneTool）一律排除。
        $this->assertNotContains('standalone-tool', $names);
        $this->assertContains('boot-write-tool', $names);
        $this->assertContains('show-table', $names);
        $this->callRegisteredTool($token, 'standalone-tool', [])->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [standalone-tool] not found.');
    }

    public function test_standalone_laravel_mcp_server_keeps_its_own_tools(): void
    {
        Mcp::web('/standalone-mcp', StandaloneMcpServer::class);
        $headers = ['Accept' => 'application/json, text/event-stream'];

        $this->postJson('/standalone-mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        ], $headers)->assertOk()->assertJsonPath('result.tools.0.name', 'standalone-tool');
        $this->postJson('/standalone-mcp', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'standalone-tool'],
        ], $headers)->assertOk()->assertJsonPath('result.content.0.text', 'Standalone tool result');
    }

    public function test_chat_tool_keeps_annotations_and_container_keeps_concrete_types(): void
    {
        $this->actingAs($this->actor(), 'web');
        $chart = collect(app(Assistant::class)->tools())->first(static fn ($tool): bool => $tool->name() === 'draw-chart');

        $this->assertInstanceOf(TurnTool::class, $chart);
        $this->assertSame(['readOnlyHint' => true], $chart->annotations());
        $this->assertInstanceOf(DrawChart::class, app()->call(static fn (DrawChart $tool): DrawChart => $tool));
    }

    public function test_native_tool_can_be_bound_to_a_cmf_tool(): void
    {
        $token = $this->actor()->createToken('Read', ['read'])->plainTextToken;
        $this->app->bind(DrawChart::class, static fn (): CmfAgentTool => new class extends CmfAgentTool
        {
            protected string $name = 'bound-draw-chart';

            public function isReadOnly(): bool
            {
                return true;
            }

            protected function execute(McpRequest $request): array
            {
                return ['value' => $request->get('value')];
            }
        });

        $this->listMcpTools($token)->assertOk()->assertJsonPath('result.tools.0.name', 'bound-draw-chart');
        $response = $this->callMcpTool($token, 'bound-draw-chart', ['value' => 'through binding'])->assertOk()
            ->assertJsonPath('result.isError', false);
        $this->assertSame(['value' => 'through binding'], json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_chart_keeps_its_mcp_payload(): void
    {
        $token = $this->actor()->createToken('Read', ['read'])->plainTextToken;
        $response = $this->callMcpTool($token, 'draw-chart', [
            'title' => 'Orders', 'labels' => ['Today'],
            'datasets' => [['label' => 'Count', 'data' => [3]]],
        ])->assertOk()->assertJsonPath('result.isError', false);

        $chart = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR)['chart'];
        $this->assertSame(['type' => 'bar', 'title' => 'Orders', 'labels' => ['Today'], 'datasets' => [['label' => 'Count', 'data' => [3]]]], $chart);
    }

    public function test_knowledge_errors_are_sanitized_in_mcp_and_chat(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        Agents::knowledgeBase(using: static fn () => throw new QueryException(
            'fixture-db', 'select ? as fixture_column', ['fixture-binding'], new PDOException('Fixture driver error'),
        ));

        $this->callMcpTool($token, 'search-knowledge-base', ['query' => 'test'])->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '工具执行失败。')
            ->assertDontSee('fixture-binding');

        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web');
        $tool = collect(app(Assistant::class)->tools())->first(static fn ($tool): bool => $tool->name() === 'search-knowledge-base');
        $this->assertInstanceOf(TurnTool::class, $tool);
        $this->assertNotInstanceOf(ApprovableTool::class, $tool);
        $this->assertSame('MCP tool error: 工具执行失败。', $tool->handle(new Request(['query' => 'test'])));
        $this->assertSame(['工具执行失败。', '工具执行失败。'], AgentToolCall::query()->where('tool', 'search-knowledge-base')->pluck('error')->all());
    }

    public function test_native_table_query_errors_are_sanitized_in_mcp_and_chat(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        config(['cmf-agent.test_table_failure' => true]);

        $this->callTable($token)->assertOk()->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '工具执行失败。')
            ->assertDontSee('fixture-binding');

        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web');
        $tool = collect(app(Assistant::class)->tools())->first(static fn ($tool): bool => $tool->name() === 'show-table');
        $this->assertInstanceOf(TurnTool::class, $tool);
        $this->assertNotInstanceOf(ApprovableTool::class, $tool);
        $this->assertSame('MCP tool error: 工具执行失败。', $tool->handle(new Request(['table' => 'test-users'])));
        $this->assertSame(['工具执行失败。', '工具执行失败。'], AgentToolCall::query()->where('tool', 'show-table')->pluck('error')->all());
    }

    private function actor(): TestUser
    {
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (): bool => true);
        Gate::define('viewAny', static fn (): bool => true);

        return TestUser::query()->create(['name' => 'Visible actor', 'email' => 'table@example.test', 'password' => 'test-only', 'abilities' => []]);
    }

    private function callTable(string $token): TestResponse
    {
        return $this->callMcpTool($token, 'show-table', ['table' => 'test-users', 'title' => 'Users', 'limit' => 1]);
    }

}
