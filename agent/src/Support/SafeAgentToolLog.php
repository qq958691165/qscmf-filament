<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Closure;
use Illuminate\Support\Facades\Log;
use Packstub\Agents\Models\AgentToolCall;
use Packstub\Agents\Support\AgentToolLog;
use Throwable;

final class SafeAgentToolLog extends AgentToolLog
{
    protected function write(Closure $write): mixed
    {
        if (! self::enabled()) {
            return null;
        }

        try {
            return (new AgentToolCall)->getConnection()->transaction($write);
        } catch (Throwable $exception) {
            Log::warning('CMF Agent tool log write failed.', ['exception_type' => $exception::class]);

            return null;
        }
    }
}
