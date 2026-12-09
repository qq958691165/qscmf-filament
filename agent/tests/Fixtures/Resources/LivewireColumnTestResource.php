<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\Pages\ListLivewireColumns;

/**
 * 阻断1：带真实 ListRecords 列表页的资源。用于验证默认列推导会在真实 HasTable 上下文里求值：
 *  - email 依赖 livewire 的 label 闭包应得到真实页面的取值（而不是退回字段名）；
 *  - email 仅在本列表页可见（visibleOn(ListLivewireColumns)）应被保留；
 *  - abilities 仅在别的 livewire 上可见，应被排除。
 */
final class LivewireColumnTestResource extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
            TextColumn::make('email')
                ->visibleOn(ListLivewireColumns::class)
                ->label(static fn ($livewire): string => '邮箱@'.class_basename($livewire)),
            TextColumn::make('abilities')->label('能力')->visibleOn('some-other-livewire'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLivewireColumns::route('/'),
        ];
    }
}
