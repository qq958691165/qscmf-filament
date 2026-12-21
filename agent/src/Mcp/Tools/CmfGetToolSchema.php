<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Quansitech\Cmf\Agent\Support\CmfAgentToolCatalog;

final class CmfGetToolSchema extends SystemTool
{
    protected string $name = 'cmf_get_tool_schema';

    protected string $title = 'Get one CMF tool schema';

    protected string $description = 'Return the complete input schema and description for one business tool by name.';

    protected function payload(Request $request): array
    {
        $name = (string) $request->get('tool_name', '');
        $tool = CmfAgentToolCatalog::find($name);

        if ($tool === null) {
            return [
                'found' => false,
                'message' => __('Tool [:name] is not available to the current user.', ['name' => $name]),
                'hint' => 'Call cmf_list_tools and use an exact name from that list. Do not guess a tool name.',
            ];
        }

        return [
            'found' => true,
            'tool' => $tool->toArray(),
        ];
    }

    /** @return array<string, array<int, mixed>> */
    protected function rules(Request $request): array
    {
        return ['tool_name' => ['required', 'string', 'max:255']];
    }
}
