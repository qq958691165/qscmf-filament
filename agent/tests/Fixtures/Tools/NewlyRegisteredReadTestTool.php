<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\CmfAgentTool;

#[IsReadOnly]
final class NewlyRegisteredReadTestTool extends CmfAgentTool
{
    protected string $name = 'newly_registered_read_test_tool';

    protected string $description = 'A tool registered after an OAuth grant was issued.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function execute(Request $request): array
    {
        return ['new_tool_executed' => true];
    }
}
