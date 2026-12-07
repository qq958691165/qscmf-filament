<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources\Pages;

use Filament\Resources\Pages\ListRecords;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\LivewireColumnTestResource;

/**
 * LivewireColumnTestResource 的真实列表页（HasTable）：用于阻断1 “真实 livewire 上下文求值”测试。
 */
final class ListLivewireColumns extends ListRecords
{
    protected static string $resource = LivewireColumnTestResource::class;
}
