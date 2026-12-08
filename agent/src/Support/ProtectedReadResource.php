<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Laravel\Mcp\Server\Methods\ReadResource;

final class ProtectedReadResource extends ProtectedToolMethod
{
    public const string RPC_METHOD = 'resources/read';

    public const string STOCK_HANDLER = ReadResource::class;
}
