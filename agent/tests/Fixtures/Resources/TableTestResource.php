<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Packstub\Agents\Concerns\InteractsWithAgent;
use Packstub\Agents\Contracts\AgentResource;
use PDOException;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

final class TableTestResource extends Resource implements AgentResource
{
    use InteractsWithAgent;

    protected static ?string $model = TestUser::class;

    public static function agentKey(): string
    {
        return 'test-users';
    }

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', TestUser::class);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('名称'),
            TextColumn::make('email')->label('邮箱'),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->where('name', 'Visible actor');
        if (config('cmf-agent.test_table_failure')) {
            $query->getQuery()->beforeQuery(static fn () => throw new QueryException(
                'fixture-db', 'select ? as fixture_column', ['fixture-binding'], new PDOException('Fixture driver error'),
            ));
        }

        return $query;
    }
}
