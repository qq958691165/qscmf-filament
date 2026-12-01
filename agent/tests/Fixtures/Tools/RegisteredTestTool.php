<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ToolRejection;

#[IsReadOnly]
final class RegisteredTestTool extends CmfAgentTool
{
    protected string $name = 'registered_test_tool';

    protected string $description = '测试用注册工具。';

    public function schema(JsonSchema $schema): array
    {
        return ['reject' => $schema->boolean()];
    }

    protected function execute(Request $request): array
    {
        if ($request->get('reject')) {
            throw new ToolRejection('请刷新记录后重试。');
        }

        return ['ok' => true];
    }
}
