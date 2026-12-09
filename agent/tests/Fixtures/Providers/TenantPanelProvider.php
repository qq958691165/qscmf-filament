<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Filament\Panel;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\Tenant;

final class TenantPanelProvider extends AdminPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->tenant(Tenant::class, 'slug');
    }
}
