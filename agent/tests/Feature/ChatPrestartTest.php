<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Support\Facades\FilamentView;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Models\Conversation;
use Packstub\Agents\AgentsServiceProvider;
use Packstub\Agents\Support\AgentChat;
use Packstub\FilamentAgents\ChatRenderHook;
use Packstub\FilamentAgents\Pages\Chat;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 首轮流式修复（prestart 先建会话）验证：
 *
 * 1. 路由挂在面板 authenticatedTenantRoutes 上，未登录不可用。
 * 2. 已登录调用新建归属当前用户的空会话并返回带该 id 的 poll/stream；与 send 的归属判断一致。
 * 3. 相同 UUID 重试返回同一会话（响应丢失也不重复创建），不同 UUID 各自独立。
 * 4. 非法 id（非 UUID、数组、对象、null、数字）一律 422，不落库。
 * 5. 不再自动清理：三小时前、带 summary、无消息的有效会话不被 prestart 删除。
 * 6. 聊天页 composer.tools 槽位渲染引导脚本，并在脚本源码层面先 prestart 再原 pump。
 */
final class ChatPrestartTest extends TestCase
{
    use RefreshDatabase;

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        // 会话/消息/摘要表来自 laravel/ai 与 packstub/agents，测试环境需自行加载。
        $this->loadMigrationsFrom(dirname((new \ReflectionClass(AiServiceProvider::class))->getFileName(), 2).'/database/migrations');
        $this->loadMigrationsFrom(dirname((new \ReflectionClass(AgentsServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    private function actor(string $email = 'prestart@example.test'): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Prestart actor',
            'email' => $email,
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }

    private function conversationsTable(): string
    {
        return config('ai.conversations.tables.conversations', 'agent_conversations');
    }

    private function conversationCount(): int
    {
        return Conversation::query()->count();
    }

    public function test_prestart_route_is_registered_on_the_panel(): void
    {
        $this->assertTrue(Route::has('filament.admin.packstub-agents.prestart'));
    }

    public function test_prestart_requires_authentication(): void
    {
        $response = $this->post('/admin/packstub-agents/chat/prestart');

        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertSame(0, $this->conversationCount());
    }

    public function test_prestart_creates_an_owned_conversation_and_returns_stream_urls(): void
    {
        $user = $this->actor();
        $this->actingAs($user, 'web');

        $id = (string) Str::uuid();
        $response = $this->postJson('/admin/packstub-agents/chat/prestart', ['id' => $id]);
        $response->assertOk();

        $this->assertSame($id, $response->json('conversation'));
        $this->assertSame(1, $this->conversationCount());

        $row = Conversation::query()->find($id);
        $this->assertNotNull($row);
        $this->assertSame(Conversation::participantType($user), $row->participant_type);
        $this->assertSame((string) $user->getKey(), (string) $row->participant_id);

        $poll = (string) $response->json('poll');
        $stream = (string) $response->json('stream');
        $url = (string) $response->json('url');

        $this->assertStringContainsString($id, $poll);
        $this->assertStringContainsString('/turn', $poll);
        $this->assertStringContainsString($id, $stream);
        $this->assertStringContainsString('/stream', $stream);
        $this->assertStringContainsString('/chat', $url);

        $this->assertTrue(AgentChat::for($user)->owns($id));
    }

    public function test_prestart_retries_with_the_same_id_are_idempotent(): void
    {
        $user = $this->actor('prestart-repeat@example.test');
        $this->actingAs($user, 'web');
        $id = (string) Str::uuid();

        $first = $this->postJson('/admin/packstub-agents/chat/prestart', ['id' => $id]);
        $second = $this->postJson('/admin/packstub-agents/chat/prestart', ['id' => $id]);

        $first->assertOk();
        $second->assertOk();
        $this->assertSame($id, $first->json('conversation'));
        $this->assertSame($id, $second->json('conversation'));
        $this->assertSame(1, $this->conversationCount());

        $anotherId = (string) Str::uuid();
        $this->postJson('/admin/packstub-agents/chat/prestart', ['id' => $anotherId])->assertOk();
        $this->assertSame(2, $this->conversationCount());
    }

    #[DataProvider('invalidIdProvider')]
    public function test_prestart_rejects_invalid_id_types_with_422(array|int|string|null $id): void
    {
        $user = $this->actor('prestart-invalid-'.md5(json_encode($id)).'@example.test');
        $this->actingAs($user, 'web');

        $this->postJson('/admin/packstub-agents/chat/prestart', ['id' => $id])
            ->assertUnprocessable();
        $this->assertSame(0, $this->conversationCount());
    }

    /** @return array<string, array{0: array<int|string, mixed>|int|string|null}> */
    public static function invalidIdProvider(): array
    {
        return [
            'array' => [['unexpected']],
            'object' => [['k' => 'v']],
            'numeric' => [12345],
            'not-a-uuid' => ['not-a-uuid'],
            'empty' => [''],
            'null' => [null],
        ];
    }

    /** P1 回归：非 prestart 创建、带 summary 的旧会话不得被删除。 */
    public function test_prestart_does_not_delete_an_old_summary_only_conversation(): void
    {
        $user = $this->actor('prestart-keep@example.test');
        $this->actingAs($user, 'web');

        $oldId = (string) Str::uuid();
        DB::table($this->conversationsTable())->insert([
            'id' => $oldId,
            'participant_type' => Conversation::participantType($user),
            'participant_id' => Conversation::participantKey($user),
            'title' => 'Continued from a summary',
            'created_at' => now()->subHours(3),
            'updated_at' => now()->subHours(3),
        ]);
        DB::table('agent_conversation_summaries')->insert([
            'conversation_id' => $oldId,
            'through_message_id' => null,
            'source_conversation_id' => null,
            'content' => 'Earlier discussion summary.',
            'created_at' => now()->subHours(3),
            'updated_at' => now()->subHours(3),
        ]);

        $this->postJson('/admin/packstub-agents/chat/prestart', ['id' => (string) Str::uuid()])
            ->assertOk();

        $this->assertTrue(Conversation::query()->whereKey($oldId)->exists(), 'old summary-only conversation was deleted');
        $this->assertSame(1, DB::table('agent_conversation_summaries')->where('conversation_id', $oldId)->count());
        // 旧会话 + 新建会话 = 2，没有任何删除。
        $this->assertSame(2, $this->conversationCount());
    }

    public function test_chat_surface_renders_prestart_bootstrap_with_retry_and_embedded_guard(): void
    {
        $user = $this->actor('prestart-hook@example.test');
        $this->actingAs($user, 'web');

        $html = (string) FilamentView::renderHook(ChatRenderHook::COMPOSER_TOOLS_BEFORE, scopes: Chat::class);

        $this->assertStringContainsString('__cmfAgentPrestart', $html);
        $this->assertStringContainsString('packstub-agents', $html);
        $this->assertStringContainsString('prestart', $html);

        $request = strpos($html, 'fetch(url,');
        $sendPump = strpos($html, 'return originalPump();');
        $this->assertNotFalse($request);
        $this->assertNotFalse($sendPump);
        $this->assertLessThan($sendPump, $request, 'prestart must be requested before the original send pump');

        // 失败不降级发送 + 侧滑不改写地址 + 重试按钮的可执行断言在 tests/js/chat-prestart-script.mjs 中运行。
        $this->assertStringContainsString('cmfPrestartError', $html);
        $this->assertStringContainsString('state().embedded', $html);
    }
}
