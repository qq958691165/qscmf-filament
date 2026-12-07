<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 阻断3：与 TableTestResource 同 slug（=同工具名）、但未登记到面板的资源。
 * 用于验证“面板外同名候选不应抢占面板内合法工具”。
 */
final class ShadowTestResource extends Resource
{
    protected static ?string $model = TestUser::class;

    public static function getSlug(?Panel $panel = null): string
    {
        return TableTestResource::getSlug($panel);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
        ]);
    }
}
