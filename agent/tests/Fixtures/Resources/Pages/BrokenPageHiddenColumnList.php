<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\BrokenPageHiddenColumnTestResource;
use RuntimeException;

/**
 * 阻断1（第六轮）：模拟“已声明列表页但最终表格初始化失败”的情形。
 * table() 直接抛错，使 buildTable() 拿不到最终 Table，用于验证不会再回退资源级 configureTable()。
 */
final class BrokenPageHiddenColumnList extends ListRecords
{
    protected static string $resource = BrokenPageHiddenColumnTestResource::class;

    public function table(Table $table): Table
    {
        throw new RuntimeException('列表页表格初始化失败（测试用）');
    }
}
