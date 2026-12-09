<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Filament\Panel;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\TableTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\WritableTestResource;

final class WriteTestPanelProvider extends AdminPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->resources([
            WritableTestResource::class,
            TableTestResource::class,
        ]);
    }
}
