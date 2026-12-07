<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\Resources;

use Filament\Resources\Resource;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 未覆写 table() 的资源：用于验证阻断1——列清单不会为空到“记录仍带 id”的不一致，
 * 而是回退到确定的主键列。
 */
final class BareTestResource extends Resource
{
    protected static ?string $model = TestUser::class;
}
