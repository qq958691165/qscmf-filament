<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Laravel\Mcp\Request;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\Support\HandlesToolResponses;

abstract class CmfAgentTool extends AgentTool
{
    use HandlesToolResponses;

    final protected function run(Request $request): array
    {
        return $this->execute($request);
    }

    /** @return array<string, mixed> */
    abstract protected function execute(Request $request): array;
}
