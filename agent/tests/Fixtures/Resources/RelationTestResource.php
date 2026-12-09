<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 带关联字段的 Resource（TestUser.profile）。用于验证阻断2：关联模型公开字段保留、
 * 隐藏字段（TestProfile.secret）在最终响应里被逐段拦截。
 */
final class RelationTestResource extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
            TextColumn::make('profile.bio')->label('简介'),
        ]);
    }
}
