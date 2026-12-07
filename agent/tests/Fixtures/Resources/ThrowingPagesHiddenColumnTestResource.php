<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use RuntimeException;

/**
 * 第七轮·阻断1：声明列表页的过程中 getPages() 直接抛异常（无法判定是否声明了列表页）。
 * 期望：按“无法解析”处理——只保留经敏感检查的主键，绝不回退到资源级 table() 的 name/email。
 */
final class ThrowingPagesHiddenColumnTestResource extends Resource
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
        throw new RuntimeException('getPages 初始化失败（测试用）');
    }
}
