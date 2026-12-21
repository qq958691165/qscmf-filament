<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Mcp\Tools;

use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Base for the four fixed MCP entry points. These are system tools: unlike
 * business tools they must remain callable before a person has signed in.
 */
abstract class SystemTool extends Tool
{
    /** @param array<string, mixed> $payload */
    abstract protected function payload(Request $request): array;

    public function handle(Request $request): Response|ResponseFactory
    {
        try {
            $arguments = $request->validate($this->rules($request));
        } catch (ValidationException $exception) {
            return Response::error(__('Invalid arguments: :errors', [
                'errors' => implode(' ', $exception->validator->errors()->all()),
            ]));
        }

        return Response::structured($this->payload($request->merge($arguments)));
    }

    /** @return array<string, array<int, mixed>> */
    protected function rules(Request $request): array
    {
        return [];
    }
}
