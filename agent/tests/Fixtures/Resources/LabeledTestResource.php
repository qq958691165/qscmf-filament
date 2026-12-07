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
 * 标题中文化回归夹具：单资源同时开放四类工具（list/get/create/update），
 * 用中文 modelLabel / pluralModelLabel 验证 title() 取自资源标签而非类名哈希。
 */
final class LabeledTestResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = LabeledItem::class;

    protected static ?string $modelLabel = "样例";

    protected static ?string $pluralModelLabel = "样例集合";

    public static function agentKey(): string
    {
        return "labeled-items";
    }

    public static function canViewAny(): bool
    {
        return true;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make("title")->label("标题"),
            TextColumn::make("slug")->label("标识"),
        ]);
    }
}
