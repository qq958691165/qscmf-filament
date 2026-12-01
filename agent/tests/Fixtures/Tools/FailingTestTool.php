<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Illuminate\Database\QueryException;
use Laravel\Mcp\Request;
use PDOException;
use Quansitech\Cmf\Agent\CmfAgentTool;

final class FailingTestTool extends CmfAgentTool
{
    protected string $name = 'failing_test_tool';

    protected string $description = 'Exercises safe error reporting.';

    protected function execute(Request $request): array
    {
        throw new QueryException('fixture-db', 'select ? as fixture_column', ['fixture-binding'], new PDOException('Fixture error'));
    }
}
