<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Tools;

use Laravel\Mcp\Request;
use Packstub\Agents\Mcp\AgentTool;

/**
 * 直接继承 vendor AgentTool 的业务工具（不经 CmfAgentTool）：用来确认包装层
 * ProtectedAgentTool 不会把 vendor 的令牌形态拦截（read/write、tool:{name}）
 * 带进 CMF 的四个固定入口。它不是只读工具，所以旧形态下 read 令牌会被拒。
 */
final class VendorWriteTestTool extends AgentTool
{
    protected string $name = 'vendor_write_test_tool';

    protected string $title = 'Vendor write tool';

    protected string $description = 'A write tool that inherits the vendor base class directly.';

    protected function run(Request $request): array
    {
        return ['saved' => true];
    }
}
