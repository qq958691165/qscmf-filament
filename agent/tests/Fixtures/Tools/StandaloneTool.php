<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

final class StandaloneTool extends Tool
{
    public function handle(): Response
    {
        return Response::text('Standalone tool result');
    }
}
