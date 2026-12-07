<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\CmfAgentTool;

/** 三路同名测试：模拟“Resource 生成”来源，工具名由 config('cmf-agent.test_dup_tool_name') 指定。 */
#[IsReadOnly]
final class DuplicateNameToolB extends CmfAgentTool
{
    public function name(): string
    {
        return (string) config('cmf-agent.test_dup_tool_name', 'dup-name');
    }

    protected function execute(Request $request): array
    {
        return ['source' => 'generated'];
    }
}
