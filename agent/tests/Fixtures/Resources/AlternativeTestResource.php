<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 一个有效的 Resource，但**不**注册到测试面板，用于验证“白名单含有效 Resource 类、
 * 但该类未注册到目标面板”时工具被跳过（阻断3）。
 */
final class AlternativeTestResource extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
        ]);
    }
}
