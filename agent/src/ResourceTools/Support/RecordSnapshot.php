<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\ResourceTools\Support;

use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * 记录并发快照：对一条记录的完整原始属性做规范化后取哈希。
 *
 * 用于 update 的“跨通道防覆盖”：版本表只记录 Agent 写入，普通 Filament / Eloquent /
 * 队列 / 其它进程的写入不会推进版本；只有读取时的记录快照能在记录锁内比较出这些变化。
 *
 * 输入契约：调用方必须传入同一连接上按主键重载的“完整真实记录”（无脱敏投影、无计算列、
 * 无显式 select 缩小字段）；只含投影列的模型会让哈希覆盖不全，从而漏掉普通写入。
 * 无法取得完整记录时调用方必须 fail-closed，不得生成看似有效的快照。
 *
 * 边界：只覆盖当前记录本身的原始字段（getAttributes），不覆盖关联模型的变化；
 * 本包不宣称关联变化会触发冲突。需要关联一致性时请由业务层自行校验。
 *
 * 规范化规则（v2，APP_KEY 域分离 HMAC）：
 *  - 只读模型原始属性（getAttributes），忽略内部版本列 __agent_version；
 *  - 标量原样参与，日期统一 ISO8601 ATOM，枚举取底层值，数组按键递归规范化；
 *  - 键名 ksort 后 json_encode 固定选项，再 HMAC-SHA256；任何无法安全规范化的值返回 null，
 *    调用方必须据此保守拒绝（fail-closed）。
 */
final class RecordSnapshot
{
    public const PREFIX = 'v2';

    /** @var list<string> */
    private const IGNORED_ATTRIBUTES = ['__agent_version'];

    public static function for(Model $record): ?string
    {
        try {
            $attributes = $record->getAttributes();
        } catch (Throwable) {
            return null;
        }

        $normalized = [];

        foreach ($attributes as $key => $value) {
            $key = (string) $key;

            if ($key === '' || in_array($key, self::IGNORED_ATTRIBUTES, true)) {
                continue;
            }

            $norm = self::normalize($value);

            if (! $norm[0]) {
                return null;
            }

            $normalized[$key] = $norm[1];
        }

        ksort($normalized);

        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        if (! is_string($json)) {
            return null;
        }

        $key = config('app.key');
        $cipher = (string) config('app.cipher', 'AES-256-CBC');

        if (! is_string($key) || $key === '') {
            return null;
        }

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true);
        }

        if (! is_string($key) || ! \Illuminate\Encryption\Encrypter::supported($key, $cipher)) {
            return null;
        }

        // Domain separation: never use the application's encryption key directly as a snapshot MAC key.
        $macKey = hash_hmac('sha256', 'cmf-agent:record-snapshot:v2', $key, true);

        return self::PREFIX.':'.hash_hmac('sha256', $json, $macKey);
    }

    public static function isValid(?string $snapshot): bool
    {
        return is_string($snapshot) && preg_match('/^v2:[0-9a-f]{64}$/', $snapshot) === 1;
    }

    /** @return array{bool, mixed} */
    private static function normalize(mixed $value): array
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return [true, $value];
        }

        if ($value instanceof \DateTimeInterface) {
            return [true, $value->format(\DateTimeInterface::ATOM)];
        }

        if ($value instanceof \BackedEnum) {
            return self::normalize($value->value);
        }

        if ($value instanceof \UnitEnum) {
            return [true, $value->name];
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $norm = self::normalize($v);

                if (! $norm[0]) {
                    return [false, null];
                }

                $out[$k] = $norm[1];
            }

            return [true, $out];
        }

        return [false, null];
    }
}
