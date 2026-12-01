<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Packstub\Agents\Jobs\RunAgentTurn;
use Packstub\Agents\Models\AgentTurn;
use Packstub\Agents\Support\AgentTurns;

final class SafeAgentTurns extends AgentTurns
{
    public const FAILURE_MESSAGE = '对话处理失败，请重试。';

    protected function dispatch(RunAgentTurn $job, bool $sync = false): void
    {
        parent::dispatch(new SafeRunAgentTurn($job->turnId, $job->runtime), $sync);
    }

    public function finish(AgentTurn $turn, string $status, ?string $error = null, ?string $text = null, array $metrics = []): void
    {
        if ($status === AgentTurn::FAILED && $error !== null && ($metrics['finish_reason'] ?? null) !== 'refused') {
            $error = self::FAILURE_MESSAGE;
        }

        parent::finish($turn, $status, $error, $text, $metrics);
    }
}
