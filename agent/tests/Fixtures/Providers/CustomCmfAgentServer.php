<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Packstub\Agents\Mcp\AgentServer;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\WritingTestTool;

final class CustomCmfAgentServer extends AgentServer
{
    protected array $tools = [WritingTestTool::class];
    protected array $resources = [];
    protected array $prompts = [];
}
