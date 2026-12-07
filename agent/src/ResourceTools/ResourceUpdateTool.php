<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools;

/**
 * 修改某个 Filament Resource 的单条记录（写入）。
 *
 * 由 ResourceToolRegistry 生成具体子类，工具名 {resourceSlug}_update。故意不带 IsReadOnly，
 * 以便聊天侧自动进入 ApprovableTool 审批。
 */
abstract class ResourceUpdateTool extends ResourceWriteTool
{
    protected string $name = 'resource_update';


    protected string $description = '修改一条资源记录（写入，需审批）。';

    public function title(): string
    {
        return __('Update :resource', ['resource' => $this->label()]);
    }


    protected function operation(): string
    {
        return 'update';
    }
}
