<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

/**
 * 新建某个 Filament Resource 的记录（写入）。
 *
 * 由 ResourceToolRegistry 生成具体子类，工具名 {resourceSlug}_create。故意不带 IsReadOnly，
 * 以便聊天侧自动进入 ApprovableTool 审批。
 */
abstract class ResourceCreateTool extends ResourceWriteTool
{
    protected string $name = 'resource_create';


    protected string $description = '新建一条资源记录（写入，需审批）。';

    public function title(): string
    {
        return __('Create :resource', ['resource' => $this->label()]);
    }


    protected function operation(): string
    {
        return 'create';
    }
}
