<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http\Controllers;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Packstub\Agents\Chat\ChatHost;
use Packstub\Agents\Support\AgentChat;
use Packstub\Agents\Support\AgentConversationStore;
use RuntimeException;

/**
 * 先创建空会话并返回 poll/stream，首条 sync 发送期间即可沿用后续轮次的并行监听。
 * 不写消息、不运行 turn、不改变 driver，也不自动清理任何已有会话。
 */
final class ChatPrestartController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user() ?? Filament::auth()->user();

        abort_unless($user instanceof Model, 403);

        // 先检查类型，再 trim/UUID 校验；数组、对象、数字等输入一律返回 422。
        $id = $request->input('id');
        abort_unless(is_string($id), 422);
        $conversationId = trim($id);
        abort_unless(Str::isUuid($conversationId), 422);

        // 同一组件始终复用此 UUID：响应丢失后重试仍返回原会话，不重复创建。
        $store = $this->store();
        $chat = AgentChat::for($user);

        if (! $chat->owns($conversationId)) {
            try {
                $store->storeConversation(
                    Conversation::participantType($user),
                    Conversation::participantKey($user),
                    __('New chat'),
                    $conversationId,
                );
            } catch (QueryException $exception) {
                // 并发重试可能同时插入同一 ID；只接受当前用户已拥有的会话。
                if (! $chat->owns($conversationId)) {
                    throw $exception;
                }
            }
        }

        $host = app(ChatHost::class);

        return response()
            ->json([
                'conversation' => $conversationId,
                'poll' => $host->endpoint('turn', ['conversation' => $conversationId]),
                'stream' => $host->endpoint('stream', ['conversation' => $conversationId]),
                'url' => $host->chatUrl($conversationId),
            ])
            ->header('Cache-Control', 'no-store');
    }

    private function store(): AgentConversationStore
    {
        $store = app(AgentConversationStore::class);

        if (! $store instanceof AgentConversationStore) {
            throw new RuntimeException('Conversation store is not the Packstub agent store.');
        }

        return $store;
    }
}
