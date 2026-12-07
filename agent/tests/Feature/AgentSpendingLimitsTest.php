<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Quansitech\Cmf\Agent\Support\DefaultSpendingLimits;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 模块级花费默认值：6 个花费项默认不限制（null），env 明确配置时按 env 生效；
 * prompt_max_chars 不是花费项，保持 packstub 的 2000 默认不变。
 */
final class AgentSpendingLimitsTest extends TestCase
{
    public function test_all_spending_limits_default_to_null(): void
    {
        $limits = (array) config('packstub-agents.limits', []);

        foreach (DefaultSpendingLimits::FIELDS as $field) {
            $this->assertNull($limits[$field] ?? null, "{$field} should default to null (unlimited)");
            $this->assertNull(config("cmf-agent.spend_limits.{$field}"), "cmf-agent.spend_limits.{$field} should be null without env");
        }
    }

    public function test_prompt_max_chars_keeps_the_packstub_default(): void
    {
        $this->assertSame(2000, config('packstub-agents.limits.prompt_max_chars'));
    }

    public function test_configured_values_are_cast_to_int_and_blanks_become_unlimited(): void
    {
        $result = DefaultSpendingLimits::apply(
            [
                'prompt_max_chars' => 2000,
                'turns_per_day' => 150,
                'tokens_per_day' => 600000,
                'custom_key' => 'kept',
            ],
            [
                'turns_per_minute' => '7',
                'turns_per_day' => '',
                'tokens_per_day' => null,
                'tokens_per_month' => '123',
                'user_tokens_per_day' => '0',
                'user_tokens_per_month' => '456',
            ],
        );

        $this->assertSame(7, $result['turns_per_minute']);
        $this->assertNull($result['turns_per_day']);
        $this->assertNull($result['tokens_per_day']);
        $this->assertSame(123, $result['tokens_per_month']);
        $this->assertSame(0, $result['user_tokens_per_day']);
        $this->assertSame(456, $result['user_tokens_per_month']);
        // prompt_max_chars 与其他键不受覆盖影响。
        $this->assertSame(2000, $result['prompt_max_chars']);
        $this->assertSame('kept', $result['custom_key']);
    }

    public function test_apply_is_idempotent(): void
    {
        $once = DefaultSpendingLimits::apply(['prompt_max_chars' => 2000], []);
        $twice = DefaultSpendingLimits::apply($once, []);

        $this->assertSame($once, $twice);
    }
}
