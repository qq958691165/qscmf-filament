<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 第七轮·阻断2：仅用于“工具名前缀哈希碰撞/歧义拒绝”回归。
 * 与另一夹具共享 slug，配合测试注入的前缀解析器强制产生相同前缀；不参与其它用例。
 */
final class CollisionPrefixTestResourceA extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'collision-x';
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
            TextColumn::make('email')->label('邮箱'),
        ]);
    }
}
