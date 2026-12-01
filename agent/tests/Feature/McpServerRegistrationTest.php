<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Packstub\Agents\AgentsManager;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\CustomAgentServer;
use Quansitech\Cmf\Agent\Tests\TestCase;

final class McpServerRegistrationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Testbench calls this after registering service providers and before booting them.
        Agents::useServer(CustomAgentServer::class);
    }

    public function test_server_selected_before_boot_is_used_by_both_facade_and_container(): void
    {
        $this->assertSame(Agents::getFacadeRoot(), app(AgentsManager::class));
        $this->assertSame(CustomAgentServer::class, app(AgentsManager::class)->serverClass());
    }
}
