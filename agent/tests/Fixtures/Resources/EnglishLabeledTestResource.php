<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Packstub\Agents\Concerns\InteractsWithAgent;
use Packstub\Agents\Contracts\AgentResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\LabeledItem;

/**
 * 区域切换回归夹具：英文 modelLabel / pluralModelLabel，
 * 验证四类工具标题在 en 下走英文模板、zh_CN 下走中文模板。
 */
final class EnglishLabeledTestResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = LabeledItem::class;

    protected static ?string $modelLabel = 'Order';

    protected static ?string $pluralModelLabel = 'Orders';

    public static function agentKey(): string
    {
        return 'english-labeled-items';
    }

    public static function canViewAny(): bool
    {
        return true;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('Title'),
            TextColumn::make('slug')->label('Slug'),
        ]);
    }
}
