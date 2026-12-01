<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Laravel\Mcp\Server\Methods\Ping;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Packstub\Agents\Mcp\AgentServer;
use Packstub\FilamentAgents\Mcp\Tools\ShowTable;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\BootWriteTool;
use Quansitech\Cmf\Agent\Tests\Fixtures\Tools\StandaloneTool;
use RuntimeException;

final class CustomAgentServer extends AgentServer
{
    protected array $tools = [ShowTable::class, StandaloneTool::class];

    protected function boot(): void
    {
        if (is_array($methods = config('cmf-agent.test_reregister_stock_methods'))) {
            if (! $this->transport instanceof HttpTransport || $this->transport->headers()->get('X-Server-Test') !== 'boot-transport') {
                throw new RuntimeException('Missing expected HTTP transport headers during boot.');
            }

            $this->addMethod('tools/list', $methods[0]);
            $this->addMethod('tools/call', $methods[1]);
        }

        if (config('cmf-agent.test_replace_tool_list')) {
            app()->alias(Ping::class, 'test.custom.mcp.list');
            $this->addMethod('tools/list', 'test.custom.mcp.list');
        }

        if (config('cmf-agent.test_defer_boot_tool')) {
            $this->tools[ToolSearch::class] = [BootWriteTool::class];

            return;
        }

        $this->tools[] = BootWriteTool::class;
    }
}
