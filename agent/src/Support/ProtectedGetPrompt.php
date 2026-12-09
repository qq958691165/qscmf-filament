<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\GetPrompt;

final class ProtectedGetPrompt extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'prompts/get';

    public const string STOCK_HANDLER = GetPrompt::class;
}
