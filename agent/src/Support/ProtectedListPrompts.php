<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\ListPrompts;

final class ProtectedListPrompts extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'prompts/list';

    public const string STOCK_HANDLER = ListPrompts::class;
}
