<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Packstub\Agents\Concerns\InteractsWithAgent;
use Packstub\Agents\Contracts\AgentResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\DefaultWritableItem;

/**
 * W35 混合场景夹具：默认数据库连接上的可写资源（四类工具全开）。
 * 与运行在非默认连接上的 WritableTestResource 同场出现，验证隔离不误伤默认资源。
 */
final class DefaultWritableTestResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = DefaultWritableItem::class;

    public static function agentKey(): string
    {
        return 'default-writable-items';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')
                ->label('标题')
                ->required()
                ->maxLength(255),
            Select::make('status')
                ->label('状态')
                ->options(['draft' => '草稿', 'live' => '已发布']),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label('标题'),
            TextColumn::make('status')->label('状态'),
        ]);
    }
}
