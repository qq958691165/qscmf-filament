<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Assistant;

use InvalidArgumentException;

/**
 * Base URL 校验与归一化（保存、测试连接、拉取模型三处共用同一套规则）。
 *
 * 规则：必须 http/https、不能为空、不能带用户名密码或查询串；默认只允许 https，
 * 明文 http 仅允许 localhost / 127.0.0.1（本机自建网关场景）。失败抛出带中文提示的
 * InvalidArgumentException，消息不含任何密钥。
 */
final class BaseUrl
{
    /** @var list<string> */
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    public static function normalize(?string $url): string
    {
        $url = trim((string) $url);

        if ($url === '') {
            throw new InvalidArgumentException('请填写 Base URL。');
        }

        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new InvalidArgumentException('Base URL 格式无效。');
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidArgumentException('Base URL 必须是 http:// 或 https:// 开头的有效地址。');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Base URL 只支持 http:// 或 https:// 协议。');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Base URL 不能包含用户名或密码。');
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Base URL 不能包含查询参数或锚点。');
        }

        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            throw new InvalidArgumentException('Base URL 端口无效。');
        }

        if ($scheme === 'http' && ! in_array($host, self::LOOPBACK_HOSTS, true)) {
            throw new InvalidArgumentException('出于安全考虑，Base URL 只允许 https；http 仅支持 localhost 或 127.0.0.1。');
        }

        return rtrim($url, '/');
    }

    public static function isValid(?string $url): bool
    {
        try {
            self::normalize($url);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
