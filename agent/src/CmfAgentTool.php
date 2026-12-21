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
     * 令牌层：访问令牌只证明“是谁”，不再限制“能做什么”。
     *
     * 产品口径已取消面向用户的读写分开授权与逐工具授权：一个 CMF 访问令牌可以调用当前
     * 用户此刻被允许的全部业务工具，权限每次都按当前角色、租户、工具可用性与业务 Policy
     * 现算（见 CmfAgentToolCatalog 与各工具的执行层校验）。这里只把两个与令牌无关的父类
     * 拦截挡掉：vendor 的 read 令牌看不见写工具，以及 tool:{name} 逐工具点名。
     *
     * 注意不能直接放行：父类 tokenRefusal() 对非只读工具还要求 write 能力，而设备授权
     * 令牌默认不带 read/write，所以这里返回 null 是“不按令牌形态设限”，不是“不做校验”。
     */
    public function tokenRefusal(): ?string
    {
        return null;
    }

    /** @return array<string, mixed> */
    abstract protected function execute(Request $request): array;
}
