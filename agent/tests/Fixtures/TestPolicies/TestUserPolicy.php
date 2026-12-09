<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Fixtures\TestPolicies;

use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;

/**
 * 真实签名的 Policy：viewAny($user) / view($user, $record)。
 * 用于证明注册层用 viewAny（不传记录）不会触发 view() 的缺参异常（阻断1）。
 *
 * 注意：刻意放在非 “Models” 同级 “Policies” 命名空间，避免 Laravel 的 Policy 自动发现
 * 影响其它用例；本用例通过 Gate::policy() 显式注册。
 */
final class TestUserPolicy
{
    public function viewAny(TestUser $user): bool
    {
        return true;
    }

    public function view(TestUser $user, TestUser $record): bool
    {
        return true;
    }
}
