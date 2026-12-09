<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\ListResourceTemplates;

final class ProtectedListResourceTemplates extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'resources/templates/list';

    public const string STOCK_HANDLER = ListResourceTemplates::class;
}
