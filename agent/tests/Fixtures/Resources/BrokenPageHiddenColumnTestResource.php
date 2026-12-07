<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\Pages\BrokenPageHiddenColumnList;

/**
 * 阻断1（第六轮）：资源声明了列表页（其 table() 会抛错），同时资源级 table() 又声明 name+email。
 * 期望：拿不到页面最终 Table 时，默认列只保留经敏感检查的主键，绝不回退到资源级 name/email。
 */
final class BrokenPageHiddenColumnTestResource extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
            TextColumn::make('email')->label('邮箱'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => BrokenPageHiddenColumnList::route('/'),
        ];
    }
}
