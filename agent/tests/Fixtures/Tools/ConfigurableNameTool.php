<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\CmfAgentTool;

/**
 * 工具名可在测试中通过 config('cmf-agent.test_tool_name') 动态指定，
 * 用于验证“手写工具与自动生成工具同名时手写优先”的去重逻辑。
 */
#[IsReadOnly]
final class ConfigurableNameTool extends CmfAgentTool
{
    public function name(): string
    {
        return (string) config('cmf-agent.test_tool_name', 'configurable-name-tool');
    }

    protected function execute(Request $request): array
    {
        return ['ok' => true];
    }
}
