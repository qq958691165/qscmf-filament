<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Providers;

use Filament\Panel;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\CollisionPrefixTestResourceA;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\CollisionPrefixTestResourceB;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\HiddenKeyTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\PageHiddenColumnTestResource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\SameSlugTestResourceA;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\SameSlugTestResourceB;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\StringableValueTestResource;

final class HardeningPanelProvider extends AdminPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->resources([
            PageHiddenColumnTestResource::class,
            HiddenKeyTestResource::class,
            StringableValueTestResource::class,
            SameSlugTestResourceA::class,
            SameSlugTestResourceB::class,
            CollisionPrefixTestResourceA::class,
            CollisionPrefixTestResourceB::class,
        ]);
    }
}
