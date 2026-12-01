<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Laravel\Mcp\Server;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\StandaloneTool;

final class StandaloneMcpServer extends Server
{
    protected array $tools = [StandaloneTool::class];
}
