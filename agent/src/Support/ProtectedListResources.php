<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\ListResources;

final class ProtectedListResources extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'resources/list';

    public const string STOCK_HANDLER = ListResources::class;
}
