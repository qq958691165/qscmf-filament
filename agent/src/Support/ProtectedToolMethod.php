<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Packstub\Agents\Mcp\AgentTool;

/**
 * Wraps the stock tools/list, tools/call, resources/* and prompts/* methods.
 *
 * The only thing this wrapper still decides is the shape of the token: a
 * wildcard token is never honoured. read/write abilities are no longer a
 * user-facing grant (CMF access tokens only say who the person is; tool
 * eligibility is computed per request from the current role, tenant, tool
 * availability and business Policy), so the old "read token cannot see read
 * tools" filtering is gone. Everything else is passed to the registered
 * handler unchanged.
 */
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
        if (self::wildcardDenied()) {
            if (static::RPC_METHOD === 'resources/list' || static::RPC_METHOD === 'resources/templates/list' || static::RPC_METHOD === 'prompts/list') {
                $key = match (static::RPC_METHOD) {
                    'resources/list' => 'resources',
                    'resources/templates/list' => 'resourceTemplates',
                    default => 'prompts',
                };

                return JsonRpcResponse::result($request->id, [$key => []]);
            }

            return JsonRpcResponse::error($request->id, -32602, 'This access token may not be used with CMF agents.');
        }

        if (static::STOCK_HANDLER === $this->handler::class) {
            $context = ProtectServerTools::context($context);
        }

        return $this->handler->handle($request, $context);
    }

    /** A token holding "*" is refused everywhere; a request without a token is not. */
    private static function wildcardDenied(): bool
    {
        $token = AgentTool::accessToken();

        return $token !== null && $token->can('*');
    }
}
