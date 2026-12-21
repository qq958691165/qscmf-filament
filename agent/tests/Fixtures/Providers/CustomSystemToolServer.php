<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Packstub\Agents\Mcp\AgentServer;
use Quansitech\Cmf\Agent\Mcp\Tools\CmfCallTool;

final class CustomSystemToolServer extends AgentServer
{
    protected array $tools = [CmfCallTool::class];

    protected array $resources = [];

    protected array $prompts = [];
}
