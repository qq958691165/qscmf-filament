<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Packstub\Agents\Events\ToolAuthorized;
use Packstub\Agents\Facades\Agents;
use Packstub\Agents\Mcp\AgentTool;
use Packstub\Agents\Models\AgentToolCall;
use Packstub\Agents\Support\AgentToolLog;
use Throwable;

abstract class CmfAgentTool extends AgentTool
{
    final public function handle(Request $request): Response
    {
        $log = app(AgentToolLog::class);
        $call = null;
        $startedAt = microtime(true);

        try {
            $call = $log->start($this->name(), $this->ability(), $request->all());
            if (($refused = $this->callRefusal()) !== null) {
                [$message, $by] = $refused;
                $log->refused($call, $by, $message);

                return $this->refused($request, $message, $by);
            }

            $readOnly = $this->isReadOnly();
            ToolAuthorized::dispatch($this, $this->ability(), $request->all(), true);
            $result = $this->run($request);
        } catch (ToolRejection $exception) {
            return $this->failure($log, $call, $exception->getMessage(), $startedAt);
        } catch (ValidationException $exception) {
            $message = __('Invalid arguments: :errors', ['errors' => collect($exception->errors())->flatten()->join(' ')]);

            return $this->failure($log, $call, $message, $startedAt);
        } catch (Throwable $exception) {
            Log::warning('CMF Agent tool execution failed.', ['tool' => static::class, 'exception_type' => $exception::class]);

            return $this->failure($log, $call, '工具执行失败。', $startedAt);
        }

        try {
            foreach (Agents::toolResultMaps() as $map) {
                $result = $map($result, $this, $request);
            }

            $response = Response::json($result);
        } catch (Throwable $exception) {
            Log::warning('CMF Agent tool result processing failed.', ['tool' => static::class, 'exception_type' => $exception::class]);

            if ($readOnly) {
                return $this->failure($log, $call, '工具执行失败。', $startedAt);
            }

            // execute() already returned. The write may have committed, so never retry it here.
            $result = [
                'executed' => true,
                'result_available' => false,
                'message' => '写入工具已执行，结果无法返回。请先查询当前状态，再决定是否需要重试。',
            ];
            $response = Response::json($result);
        }

        try {
            $log->succeeded($call, $result, $startedAt);
        } catch (Throwable $exception) {
            Log::warning('CMF Agent tool success log failed.', ['tool' => static::class, 'exception_type' => $exception::class]);
        }

        return $response;
    }

    private function failure(AgentToolLog $log, ?AgentToolCall $call, string $message, float $startedAt): Response
    {
        try {
            $log->failed($call, $message, $startedAt);
        } catch (Throwable $exception) {
            Log::warning('CMF Agent tool failure log failed.', ['tool' => static::class, 'exception_type' => $exception::class]);
        }

        return Response::error($message);
    }

    final protected function run(Request $request): array
    {
        return $this->execute($request);
    }

    /** @return array<string, mixed> */
    abstract protected function execute(Request $request): array;
}
