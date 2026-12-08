<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Packstub\Agents\Concerns\InteractsWithAgent;
use Packstub\Agents\Contracts\AgentResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use RuntimeException;

/**
 * 发现期隔离测试夹具：getEloquentQuery() 直接抛错，模拟“一个资源查询不可用”。
 */
final class ThrowingQueryTestResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = TestUser::class;

    public static function agentKey(): string
    {
        return 'throwing-query';
    }

    public static function getEloquentQuery(): Builder
    {
        throw new RuntimeException('fixture: resource query exploded');
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')]);
    }
}
