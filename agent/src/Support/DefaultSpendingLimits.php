<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

/**
 * 模块级的 AI 花费默认值覆盖。
 *
 * packstub 的 AgentLimits::effective() 读取 packstub-agents.limits；这里只在
 * cmf-agent 模块内覆盖 6 个花费项，不改 vendor 默认配置，也不动运营 AI limits 页。
 * null 表示禁用该项限制；env 配了值（configured 非 null/空串）则按 env 转 int 保留。
 */
final class DefaultSpendingLimits
{
    /** @var list<string> */
    public const FIELDS = [
        'turns_per_minute',
        'turns_per_day',
        'tokens_per_day',
        'tokens_per_month',
        'user_tokens_per_day',
        'user_tokens_per_month',
    ];

    /**
     * @param  array<string, mixed>  $limits
     * @param  array<string, mixed>  $configured
     * @return array<string, mixed>
     */
    public static function apply(array $limits, array $configured): array
    {
        foreach (self::FIELDS as $field) {
            $value = $configured[$field] ?? null;
            $limits[$field] = ($value === null || $value === '') ? null : (int) $value;
        }

        return $limits;
    }
}
