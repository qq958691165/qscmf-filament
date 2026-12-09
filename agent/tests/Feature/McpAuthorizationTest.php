<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Tools\Request as AiRequest;
use Laravel\Sanctum\SanctumServiceProvider;
use Packstub\Agents\Ai\TurnTool;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Jobs\RunAgentTurn;
use Packstub\Agents\Models\AgentToolCall;
use Packstub\Agents\Models\AgentTurn;
use Packstub\Agents\Support\AgentTurns;
use Packstub\FilamentAgents\Pages\AgentAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\FailingTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\RegisteredTestTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;
use Quansitech\Cmf\Agent\Tests\TestCase;

final class McpAuthorizationTest extends TestCase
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
        $app['config']->set('cmf-agent.tools', [RegisteredTestTool::class, FailingTestTool::class, WritingTestTool::class]);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.tool_log.enabled', true);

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

    public function test_mcp_checks_authentication_token_abilities_and_current_permission(): void
    {
        $this->mcp()->assertUnauthorized();
        $this->mcp('not-a-token')->assertUnauthorized();

        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $this->mcp($token)->assertOk();
        $this->mcp($actor->createToken('Wildcard', ['*'])->plainTextToken)->assertForbidden();
        $this->mcp($actor->createToken('Other scope', ['tool:registered_test_tool'])->plainTextToken)->assertForbidden();

        $actor->update(['abilities' => []]);
        $this->mcp($token)->assertForbidden();
    }

    public function test_read_tokens_and_tool_scopes_limit_available_calls(): void
    {
        Agents::knowledgeBase(using: static fn (): array => []);
        $actor = $this->actor();
        $readToken = $actor->createToken('Read', ['read'])->plainTextToken;
        $scopedToken = $actor->createToken('Scoped', ['write', 'tool:registered_test_tool'])->plainTextToken;

        $this->mcp($readToken)->assertOk()->assertJsonPath('result.tools.0.name', 'registered_test_tool')->assertJsonCount(2, 'result.tools')->assertJsonPath('result.tools.1.name', 'search-knowledge-base');
        $this->mcp($readToken, 'failing_test_tool')->assertStatus(400)->assertJsonPath('error.message', 'Tool [failing_test_tool] not found.');
        // read 与 write 独立：write-only 令牌看不到、也调不到只读工具。
        $this->mcp($scopedToken, 'registered_test_tool')->assertStatus(400);
        $this->mcp($scopedToken, 'failing_test_tool')->assertStatus(400);
        // read-only 令牌不能调用写工具。
        $this->mcp($readToken, 'writing_test_tool')->assertStatus(400);
        // 同时具备 read+write 的令牌可按各自权限调用只读工具。
        $bothToken = $actor->createToken('Both', ['read', 'write', 'tool:registered_test_tool'])->plainTextToken;
        $this->mcp($bothToken, 'registered_test_tool')->assertOk()->assertJsonPath('result.isError', false);
    }

    public function test_mcp_middleware_rejects_unsupported_panel_and_stale_route(): void
    {
        $token = $this->actor()->createToken('Read', ['read'])->plainTextToken;
        config(['cmf-agent.panel' => 'other']);
        $this->mcp($token)->assertForbidden();

        Route::post('/mcp', static fn () => response()->noContent());
        $this->mcp($token)->assertStatus(503);
        config(['cmf-agent.enable_packstub_mcp' => false]);
        $this->mcp($token)->assertNotFound();
    }

    public function test_database_errors_are_safe_in_mcp_chat_bridge_and_tool_log(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Write', ['write'])->plainTextToken;
        $this->mcp($token, 'failing_test_tool')->assertOk()
            ->assertJsonPath('result.isError', true)
            ->assertJsonPath('result.content.0.text', '工具执行失败。');

        $this->actingAs($actor, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $output = (new TurnTool(app(FailingTestTool::class)))->handle(new AiRequest([]));
        $this->assertStringContainsString('工具执行失败。', $output);
        foreach (['fixture-db', 'fixture_column', 'fixture-binding', 'Fixture error'] as $part) {
            $this->assertStringNotContainsString($part, $output);
        }
        $this->assertSame(['工具执行失败。', '工具执行失败。'], AgentToolCall::query()->where('tool', 'failing_test_tool')->pluck('error')->all());
    }

    public function test_manual_token_page_is_never_registered_and_its_route_is_refused(): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Read', ['read'])->plainTextToken;
        $this->actingAs($actor, 'web');

        // The manual token page is gone for good: only the Agent 接入 guide page is registered,
        // and no config value brings the hand-minted token table back.
        $this->assertFalse(Route::has('filament.admin.pages.agent-access'));
        $this->assertTrue(Route::has('filament.admin.pages.agent-guide'));
        $this->assertFalse(AgentAccess::canAccess());

        // Neither a cached route nor the token system master switch revives it.
        $this->get('/admin/agent-access')->assertNotFound();

        config(['cmf-agent.agent_access' => false]);
        $this->assertFalse(AgentAccess::canAccess());
        $this->get('/admin/agent-access')->assertNotFound();
        $this->mcp($token)->assertOk();

        config(['cmf-agent.agent_access' => true]);
        $this->assertFalse(AgentAccess::canAccess());
        $this->get('/admin/agent-access')->assertNotFound();
        $this->mcp($token)->assertOk();
    }

    public function test_result_mapper_failure_and_public_rejection_are_handled_separately(): void
    {
        $token = $this->actor()->createToken('Read', ['read'])->plainTextToken;
        Agents::mapToolResultsUsing(static fn () => throw new \RuntimeException('Internal mapper details'));
        $this->mcp($token, 'registered_test_tool')->assertJsonPath('result.content.0.text', '工具执行失败。');

        Agents::mapToolResultsUsing(null);
        $this->mcp($token, 'registered_test_tool', ['reject' => true])->assertJsonPath('result.content.0.text', '请刷新记录后重试。');
        $this->assertEqualsCanonicalizing(['工具执行失败。', '请刷新记录后重试。'], AgentToolCall::query()->pluck('error')->all());
    }

    #[DataProvider('resultFailures')]
    public function test_write_with_unavailable_result_reports_execution_and_keeps_the_write(bool $encodingFailure): void
    {
        $actor = $this->actor();
        $token = $actor->createToken('Write', ['write'])->plainTextToken;
        Agents::mapToolResultsUsing(static fn () => $encodingFailure
            ? ['value' => NAN]
            : throw new \RuntimeException('Internal mapper details'));

        $response = $this->mcp($token, 'writing_test_tool')->assertOk()->assertJsonPath('result.isError', false);
        $payload = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($payload['executed']);
        $this->assertFalse($payload['result_available']);
        $this->assertSame('Updated by tool', $actor->fresh()->name);
        $this->assertSame(AgentToolCall::SUCCEEDED, AgentToolCall::query()->sole()->status);
        $response->assertDontSee('Internal mapper details');
    }

    public static function resultFailures(): array
    {
        return ['mapper exception' => [false], 'JSON encoding' => [true]];
    }

    public function test_tool_log_storage_failure_does_not_report_raw_arguments(): void
    {
        $token = $this->actor()->createToken('Read', ['read'])->plainTextToken;
        Log::spy();
        $this->app['events']->listen('eloquent.creating: '.AgentToolCall::class, static fn () => throw new QueryException(
            'fixture-db', 'insert into fixture values (?)', ['fixture-binding'], new \PDOException('Fixture error'),
        ));

        $this->mcp($token, 'registered_test_tool')->assertOk()->assertJsonPath('result.isError', false);
        Log::shouldHaveReceived('warning')->once()->with('CMF Agent tool log write failed.', ['exception_type' => QueryException::class]);
        Log::shouldNotHaveReceived('error');
    }

    public function test_failed_turn_stores_a_public_message_and_preserves_intentional_refusals(): void
    {
        $turn = AgentTurn::query()->forceCreate([
            'id' => 'test-turn', 'conversation_id' => 'test-conversation', 'input' => [], 'status' => AgentTurn::RUNNING,
        ]);
        app(AgentTurns::class)->finish($turn, AgentTurn::FAILED, 'Internal database details');
        $this->assertSame('对话处理失败，请重试。', $turn->fresh()->error);

        app(AgentTurns::class)->finish($turn, AgentTurn::FAILED, '超过用量限制。', metrics: ['finish_reason' => 'refused']);
        $this->assertSame('超过用量限制。', $turn->fresh()->error);
    }

    public function test_database_failure_from_packstub_job_is_reported_without_raw_exception(): void
    {
        $actor = $this->actor();
        $turn = AgentTurn::query()->forceCreate([
            'id' => 'test-job-turn', 'conversation_id' => 'test-conversation', 'input' => [], 'status' => AgentTurn::PENDING,
        ]);
        Log::spy();
        $this->app['events']->listen('eloquent.retrieved: '.AgentTurn::class, static fn () => throw new QueryException(
            'fixture-db', 'select ?', ['fixture-binding'], new \PDOException('Fixture error'),
        ));
        $job = new RunAgentTurn($turn->id, ['panel' => 'admin', 'guard' => 'web', 'user' => $actor]);

        try {
            $job->handle(app(AgentTurns::class));
            $this->fail('Expected the fixture to raise a database exception.');
        } catch (QueryException $exception) {
            report($exception);
        }

        Log::shouldHaveReceived('warning')->once()->with('CMF Agent turn database operation failed.', ['exception_type' => QueryException::class]);
        Log::shouldNotHaveReceived('error');
    }

    public function test_sync_turn_database_failure_is_sanitized_in_debug_http_response(): void
    {
        config(['app.debug' => true, 'packstub-agents.chat.driver' => 'sync']);
        $turn = $this->queuedTurn();
        $this->failFirstTurnReadDuringJob();
        Route::get('/test-agent-turn', static function () use ($turn): void {
            app(AgentTurns::class)->startNext($turn->conversation_id);
        });

        $this->getJson('/test-agent-turn')->assertStatus(500)
            ->assertJsonPath('message', '对话处理失败，请重试。')
            ->assertDontSee('fixture-binding')
            ->assertDontSee('fixture_column');
    }

    public function test_queue_worker_persists_only_the_sanitized_turn_failure(): void
    {
        Schema::create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at');
        });
        config([
            'packstub-agents.chat.driver' => 'queue',
            'packstub-agents.chat.queue_connection' => 'database',
            'packstub-agents.chat.queue' => 'cmf-test',
            'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'cmf-test', 'retry_after' => 90],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
        ]);
        $turn = $this->queuedTurn();
        $this->failFirstTurnReadDuringJob();
        app(AgentTurns::class)->startNext($turn->conversation_id);

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'cmf-test', '--once' => true])->assertSuccessful();

        $failure = DB::table('failed_jobs')->sole()->exception;
        $this->assertStringContainsString('对话处理失败，请重试。', $failure);
        $this->assertStringNotContainsString('fixture-binding', $failure);
        $this->assertStringNotContainsString('fixture_column', $failure);
        $this->assertSame(AgentTurn::FAILED, $turn->fresh()->status);
    }

    private function queuedTurn(): AgentTurn
    {
        $actor = $this->actor();

        return AgentTurn::query()->forceCreate([
            'id' => 'queued-test-turn', 'conversation_id' => 'test-conversation', 'input' => [],
            'status' => AgentTurn::QUEUED, 'panel' => 'admin', 'guard' => 'web',
            'participant_id' => $actor->getKey(), 'participant_type' => $actor->getMorphClass(),
        ]);
    }

    private function failFirstTurnReadDuringJob(): void
    {
        $this->app['events']->listen(JobProcessing::class, function (): void {
            $first = true;
            $this->app['events']->listen('eloquent.retrieved: '.AgentTurn::class, static function () use (&$first): void {
                if ($first) {
                    $first = false;
                    throw new QueryException('fixture-db', 'select ? as fixture_column', ['fixture-binding'], new \PDOException('Fixture error'));
                }
            });
        });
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

    public function test_read_scope_covers_actual_registered_resources_and_prompts(): void
    {
        $actor = $this->actor();
        $writeOnly = $actor->createToken('Write only', ['write'])->plainTextToken;
        $readOnly = $actor->createToken('Read only', ['read'])->plainTextToken;

        foreach ([
            'resources/list' => 'resources',
            'resources/templates/list' => 'resourceTemplates',
            'prompts/list' => 'prompts',
        ] as $method => $key) {
            $this->mcpMethod($writeOnly, $method)->assertOk()->assertJsonPath('result.'.$key, []);
        }

        $prompts = $this->mcpMethod($readOnly, 'prompts/list')->assertOk()->json('result.prompts');
        $this->assertNotEmpty($prompts, 'AgentServer 实际注册的 prompts 必须可见');
        $promptName = (string) $prompts[0]['name'];
        $this->mcpMethod($writeOnly, 'prompts/get', ['name' => $promptName])->assertStatus(400);
        $this->mcpMethod($readOnly, 'prompts/get', ['name' => $promptName])->assertOk();

        // The stock method is wrapped even when this fixture registers no app resource.
        $this->mcpMethod($readOnly, 'resources/list')->assertOk();
        $this->mcpMethod($writeOnly, 'resources/read', ['uri' => 'cmf-agent://missing'])->assertStatus(400);
        $this->mcpMethod($readOnly, 'resources/read', ['uri' => 'cmf-agent://missing'])->assertStatus(400);
    }

    private function mcpMethod(?string $token, string $method, array $params = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => (object) $params,
        ], [
            'Authorization' => 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
        ]);
    }

    private function mcp(?string $token = null, ?string $tool = null, array $arguments = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $headers = ['Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $tool === null ? 'tools/list' : 'tools/call',
            'params' => $tool === null ? [] : ['name' => $tool, 'arguments' => (object) $arguments],
        ], $headers);
    }
}
