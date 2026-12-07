<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\PageHiddenColumnTestResource;

/**
 * 阻断1（第五轮）：覆写 table()，只保留 name 列，从而“页面级”隐藏资源里声明的 email 列。
 */
final class PageHiddenColumnList extends ListRecords
{
    protected static string $resource = PageHiddenColumnTestResource::class;

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
        ]);
    }
}
