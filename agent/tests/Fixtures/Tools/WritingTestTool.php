<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Laravel\Mcp\Request;
use Quansitech\Cmf\Agent\CmfAgentTool;

final class WritingTestTool extends CmfAgentTool
{
    protected string $name = 'writing_test_tool';

    protected string $description = 'Updates a test record.';

    protected function execute(Request $request): array
    {
        auth()->user()->update(['name' => 'Updated by tool']);

        return ['updated' => true];
    }
}
