<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 第七轮·阻断1：声明了列表页（index），但其页面类无法加载。
 * 期望：只保留经敏感检查的主键，绝不回退到资源级 table() 的 name/email。
 */
final class UnresolvablePageHiddenColumnTestResource extends Resource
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
        // index 页已声明，但页面类不存在（无法加载）；用 PageRegistration 直接持有类名，避免 :route() 立刻抛错。
        return [
            'index' => new PageRegistration(
                'Quansitech\\Cmf\\Agent\\Tests\\Fixtures\\Resources\\Pages\\DoesNotExistHiddenColumnList',
                static fn () => null,
            ),
        ];
    }
}
