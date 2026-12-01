<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Illuminate\Support\Facades\Log;
use Packstub\Agents\Jobs\RunAgentTurn;
use Packstub\Agents\Support\AgentTurns;
use RuntimeException;
use Throwable;

final class SafeRunAgentTurn extends RunAgentTurn
{
    public function handle(AgentTurns $turns): void
    {
        try {
            parent::handle($turns);
        } catch (Throwable $exception) {
            throw $this->publicFailure($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        try {
            parent::failed($exception === null ? null : new RuntimeException(SafeAgentTurns::FAILURE_MESSAGE));
        } catch (Throwable $failure) {
            throw $this->publicFailure($failure);
        }
    }

    private function publicFailure(Throwable $exception): RuntimeException
    {
        Log::warning('CMF Agent turn execution failed.', ['exception_type' => $exception::class]);

        // The HTTP renderer and failed-job provider both receive this exception.
        return new RuntimeException(SafeAgentTurns::FAILURE_MESSAGE);
    }
}
