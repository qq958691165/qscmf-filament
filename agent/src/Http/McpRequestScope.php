<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http;

use Illuminate\Http\Request;

/**
 * What an MCP request may do before the caller holds a token.
 *
 * Only the handshake and the entry point that explains how to authorize are
 * open: everything else (the tool list of the signed-in person, a single
 * schema, a call) needs a valid CMF access token. Shared by the middleware
 * that decides whether to resolve a credential and the one that answers 401.
 */
final class McpRequestScope
{
    /** The entry point that tells a client how to authorize; the only tool open to anonymous callers. */
    public const PUBLIC_TOOLS = ['cmf_authenticate'];

    public static function method(Request $request): string
    {
        $payload = $request->json()->all();

        return is_array($payload) ? (string) ($payload['method'] ?? '') : '';
    }

    /** The fixed entry tool being called; arguments.tool_name is only its business argument. */
    public static function toolName(Request $request): string
    {
        $payload = $request->json()->all();
        $params = is_array($payload) && is_array($payload['params'] ?? null) ? $payload['params'] : [];

        return (string) ($params['name'] ?? '');
    }

    public static function isPublic(Request $request): bool
    {
        $method = self::method($request);

        return in_array($method, ['initialize', 'ping'], true)
            || str_starts_with($method, 'notifications/')
            || $method === 'tools/list'
            || ($method === 'tools/call' && in_array(self::toolName($request), self::PUBLIC_TOOLS, true));
    }
}
