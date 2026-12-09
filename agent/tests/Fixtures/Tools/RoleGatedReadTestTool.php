<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Quansitech\Cmf\Agent\CmfAgentTool;

#[IsReadOnly]
final class RoleGatedReadTestTool extends CmfAgentTool
{
    protected ?string $ability = 'oauth.role.gated.read';

    protected string $name = 'role_gated_read_test_tool';

    protected string $description = 'A read tool gated by the current role.';

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function execute(Request $request): array
    {
        return ['ok' => true];
    }
}
