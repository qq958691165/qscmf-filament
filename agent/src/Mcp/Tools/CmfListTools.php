<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Mcp\Tools;

use Laravel\Mcp\Request;
use Quansitech\Cmf\Agent\Support\CmfAgentToolCatalog;

final class CmfListTools extends SystemTool
{
    protected string $name = 'cmf_list_tools';

    protected string $title = 'List CMF business tools';

    protected string $description = 'Return every business tool the current user may call right now, as names and short summaries only.';

    protected function payload(Request $request): array
    {
        $tools = array_values(CmfAgentToolCatalog::available());

        return [
            'count' => count($tools),
            'tools' => $tools,
            'note' => 'This list is computed from the current user, tenant, role and tool availability. Call cmf_get_tool_schema for one tool before cmf_call_tool.',
        ];
    }
}
