<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\ListTools;

final class ProtectedListTools extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'tools/list';

    public const string STOCK_HANDLER = ListTools::class;
}
