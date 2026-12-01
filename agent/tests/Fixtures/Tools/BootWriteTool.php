<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\ToolRejection;
use RuntimeException;

#[IsIdempotent]
final class BootWriteTool extends AgentTool
{
    protected string $title = 'Boot write tool';

    public function __construct(private readonly Request $resolvedRequest) {}

    protected function run(Request $request): array
    {
        $request->validate(['value' => 'required|string']);

        return match ($request->get('value')) {
            'reject' => throw new ToolRejection('请刷新记录后重试。'),
            'fail' => throw new RuntimeException('Private boot tool failure'),
            default => ['value' => $request->get('value'), 'injected_value' => $this->resolvedRequest->get('value')],
        };
    }
}
