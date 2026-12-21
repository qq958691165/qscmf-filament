<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Quansitech\Cmf\Agent\Support\CmfAgentToolCatalog;
use Quansitech\Cmf\Agent\Support\CmfToolInvocation;
use Quansitech\Cmf\Agent\Support\ProtectServerTools;

final class CmfCallTool extends SystemTool
{
    protected string $name = 'cmf_call_tool';

    protected string $title = 'Call one CMF business tool';

    protected string $description = 'Call a business tool by name with validated arguments. The tool repeats its own policy checks on every call.';

    protected function payload(Request $request): array
    {
        if (! ProtectServerTools::servesFixedEntry()) {
            return [
                'ok' => false,
                'message' => __('Tool [:name] is not available on this server.', ['name' => 'cmf_call_tool']),
            ];
        }

        $name = (string) $request->get('tool_name', '');
        $tool = CmfAgentToolCatalog::find($name);

        if ($tool === null) {
            return [
                'ok' => false,
                'message' => __('Tool [:name] is not available to the current user.', ['name' => $name]),
                'hint' => 'Call cmf_list_tools first. Do not retry with another identity.',
            ];
        }

        $arguments = $request->get('arguments', []);

        if (! is_array($arguments)) {
            return ['ok' => false, 'message' => 'arguments must be an object.'];
        }

        $response = $this->invoke($tool, $name, $arguments);

        if ($response === null) {
            return ['ok' => false, 'message' => 'The tool returned no result.', 'tool' => $name];
        }

        $content = $response->content;

        if (isset($content['error'])) {
            return [
                'ok' => false,
                'message' => (string) ($content['error']['message'] ?? ''),
                'tool' => $name,
            ];
        }

        $result = $content['result'] ?? [];
        $isError = (bool) ($result['isError'] ?? false);

        return [
            'ok' => ! $isError,
            'result' => $this->unwrap($result, $tool),
            'tool' => $name,
        ];
    }

    /**
     * Run the business tool through the same invoker the MCP server uses, so a
     * failure is sanitized and logged exactly as a direct call would be.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function invoke(object $tool, string $name, array $arguments): ?JsonRpcResponse
    {
        $container = app();
        $previous = $container->bound('mcp.request') ? $container->make('mcp.request') : null;

        // The invoker resolves the tool's Request from the container, so point
        // it at the business arguments rather than this entry point's own.
        $container->instance('mcp.request', new Request($arguments));

        try {
            $invoked = CmfToolInvocation::run(fn () => (new ToolInvoker)->invoke($tool, new JsonRpcRequest(1, 'tools/call', [
                'name' => $name,
                'arguments' => $arguments,
            ])));
        } finally {
            if ($previous instanceof Request) {
                $container->instance('mcp.request', $previous);
            } else {
                $container->forgetInstance('mcp.request');
            }
        }

        if ($invoked instanceof JsonRpcResponse) {
            return $invoked;
        }

        $last = null;

        foreach ($invoked as $item) {
            if ($item instanceof JsonRpcResponse && isset($item->content['result'])) {
                $last = $item;
            }
        }

        return $last;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function unwrap(array $result, object $tool): array
    {
        if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
            return $result['structuredContent'];
        }

        foreach ((array) ($result['content'] ?? []) as $part) {
            if (! is_array($part) || ($part['type'] ?? null) !== 'text' || ! is_string($part['text'] ?? null)) {
                continue;
            }

            $decoded = json_decode($part['text'], true);

            return is_array($decoded) ? $decoded : ['text' => $part['text']];
        }

        return [];
    }

    /** @return array<string, array<int, mixed>> */
    protected function rules(Request $request): array
    {
        return [
            'tool_name' => ['required', 'string', 'max:255'],
            'arguments' => ['nullable', 'array'],
        ];
    }
}
