<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Laravel\Mcp\Request;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\Support\HandlesToolResponses;

abstract class CmfAgentTool extends AgentTool
{
    use HandlesToolResponses;

    final protected function run(Request $request): array
    {
        return $this->execute($request);
    }

    /**
     * 令牌能力层：read 与 write 相互独立，write 不再隐含 read。
     *
     * 父类只拦截“非只读工具需要 write”；这里补齐“只读工具需要 read”，使 write-only
     * 令牌不能调用 list/get，read-only 令牌也不能调用写工具（父类已保证）。
     */
    public function tokenRefusal(): ?string
    {
        $refusal = parent::tokenRefusal();

        if ($refusal !== null) {
            return $refusal;
        }

        if ($this->isReadOnly()) {
            $token = static::accessToken();

            if ($token !== null && ! $token->can('read')) {
                return '该访问令牌没有 read 权限，不能调用只读工具。';
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    abstract protected function execute(Request $request): array;
}
