<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Packstub\Agents\Mcp\AgentTool;
use ReflectionProperty;

abstract class ProtectedToolMethod implements Method
{
    private readonly Method $handler;

    final public function __construct()
    {
        // Laravel resolves the RPC method before binding mcp.request.
        $registered = request()->attributes->get(self::class)[static::RPC_METHOD];
        $this->handler = app($registered);
    }

    final public function handle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        if (str_starts_with(static::RPC_METHOD, 'resources/') || str_starts_with(static::RPC_METHOD, 'prompts/')) {
            $token = \Packstub\Agents\Mcp\AgentTool::accessToken();

            if ($token !== null && ! $token->can('read')) {
                if (static::RPC_METHOD === 'resources/list' || static::RPC_METHOD === 'resources/templates/list' || static::RPC_METHOD === 'prompts/list') {
                    $key = match (static::RPC_METHOD) {
                        'resources/list' => 'resources',
                        'resources/templates/list' => 'resourceTemplates',
                        default => 'prompts',
                    };

                    return JsonRpcResponse::result($request->id, [$key => []]);
                }

                return JsonRpcResponse::error($request->id, -32602, '该访问令牌没有 read 权限。');
            }
        }

        if (static::STOCK_HANDLER === $this->handler::class) {
            $context = ProtectServerTools::context($context);
        }

        $token = AgentTool::accessToken();
        $readDenied = $token !== null && ! $token->can('read');

        if (static::RPC_METHOD === 'tools/list' && $readDenied) {
            $property = new ReflectionProperty(ServerContext::class, 'tools');
            $property->setValue($context, $context->tools()
                ->reject(static fn (Tool $tool): bool => self::isReadOnly($tool))
                ->values()
                ->all());
        }

        if (static::RPC_METHOD === 'tools/call' && $readDenied) {
            $name = $request->params['name'] ?? null;
            $tool = $context->tools()->first(static fn (Tool $tool): bool => $tool->name() === $name);

            if ($tool !== null && self::isReadOnly($tool)) {
                return JsonRpcResponse::error($request->id, -32602, '该访问令牌没有 read 权限，不能调用只读工具。');
            }
        }

        return $this->handler->handle($request, $context);
    }

    private static function isReadOnly(Tool $tool): bool
    {
        return $tool instanceof AgentTool ? $tool->isReadOnly() : AgentTool::hasReadOnlyAnnotation($tool);
    }
}
