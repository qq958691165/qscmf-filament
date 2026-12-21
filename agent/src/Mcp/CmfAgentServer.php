<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Mcp;

use Laravel\Mcp\Server\Contracts\Transport;
use Packstub\Agents\Mcp\AgentServer;
use Quansitech\Cmf\Agent\Mcp\Tools\CmfAuthenticate;
use Quansitech\Cmf\Agent\Mcp\Tools\CmfCallTool;
use Quansitech\Cmf\Agent\Mcp\Tools\CmfGetToolSchema;
use Quansitech\Cmf\Agent\Mcp\Tools\CmfListTools;

/**
 * The public MCP contract is deliberately tiny. Business tools are reached
 * through the four fixed entry points, never registered as client-visible
 * tool schemas.
 */
final class CmfAgentServer extends AgentServer
{
    protected string $name = 'CMF';

    protected string $instructions = <<<'MARKDOWN'
        This server exposes four fixed tools. First call cmf_authenticate once, then cmf_list_tools for a summary,
        cmf_get_tool_schema for the one tool you need, and cmf_call_tool to run it. Never guess tool names or arguments.
        A 401 means the authorization expired; use the official /agent-connect script. A 403 means the signed-in user
        lacks permission — do not sign in again or try another identity. Never ask the user for a password, cookie or token.
        MARKDOWN;

    /**
     * The four fixed entry points, and nothing else: no business tool schema is
     * ever registered with the client. They are assigned in the constructor and
     * deliberately not declared here, because AgentsManager::toolClasses() reads
     * the default value of this property from its declaring class — a default on
     * this subclass would replace the chat's own business tool list with them.
     */
    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->tools = [
            CmfAuthenticate::class,
            CmfListTools::class,
            CmfGetToolSchema::class,
            CmfCallTool::class,
        ];
        $this->resources = [];
        $this->prompts = [];
    }
}
