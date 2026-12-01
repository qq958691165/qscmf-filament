<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\CallTool;

final class ProtectedCallTool extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'tools/call';

    public const string STOCK_HANDLER = CallTool::class;
}
