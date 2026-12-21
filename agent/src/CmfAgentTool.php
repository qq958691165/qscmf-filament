<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Laravel\Mcp\Request;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\Support\CmfToolInvocation;
use Quansitech\Cmf\Agent\Support\HandlesToolResponses;

abstract class CmfAgentTool extends AgentTool
{
    use HandlesToolResponses;

    final protected function run(Request $request): array
    {
        return $this->execute($request);
    }

    /**
     * The fixed CMF entry point opts into live role/tenant/Policy authorization
     * without token-shape narrowing. Outside that scoped call, custom AgentServer
     * routes retain the vendor read/write and per-tool ability checks.
     */
    public function tokenRefusal(): ?string
    {
        return CmfToolInvocation::active() ? null : parent::tokenRefusal();
    }

    /** @return array<string, mixed> */
    abstract protected function execute(Request $request): array;
}
