<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 用于验证阻断1：默认列推导应排除 toggleable(isToggledHiddenByDefault:true) 的列，
 * 以及依赖 livewire 无法安全解析的 visibleOn() 列。
 */
final class ColumnVisibilityTestResource extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
            TextColumn::make('email')->label('邮箱')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('abilities')->label('能力')->visibleOn('some-other-livewire'),
        ]);
    }
}
