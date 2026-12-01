<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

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
        if (static::STOCK_HANDLER === $this->handler::class) {
            $context = ProtectServerTools::context($context);
        }

        return $this->handler->handle($request, $context);
    }
}
