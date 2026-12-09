<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Filament\Panel;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\RelationTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\TableTestResource;

final class AgentTablePanelProvider extends AdminPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->resources([
            TableTestResource::class,
            RelationTestResource::class,
        ]);
    }
}
