<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Assistant;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * 从 LLM 的 GET {base_url}/models 拉取模型列表（OpenAI 兼容格式）。
 *
 * 安全措施：
 *  - Base URL 先经 BaseUrl::normalize（https 限制 / 禁止 userinfo、query、fragment）；
 *  - 不跟随重定向（allow_redirects=false，3xx 直接判失败），避免被跳到别的主机；
 *  - 响应体流式读取并设字节上限，超限立即中止；
 *  - 只解析 JSON 的 data[].id（对象数组或字符串数组），忽略其余字段；
 *  - 失败提示只给中文说明与 HTTP 状态，不回显响应原文、不回显密钥；
 *  - 缓存键是 provider + base_url + key 的 sha256，明文 key 不进缓存键、日志或异常。
 */
final class ModelListFetcher
{
    /**
     * @return array{ok: bool, models: list<string>, message: string}
     */
    public function fetch(string $provider, ?string $baseUrl, ?string $key, bool $force = false): array
    {
        try {
            $baseUrl = BaseUrl::normalize($baseUrl);
        } catch (InvalidArgumentException $exception) {
            return ['ok' => false, 'models' => [], 'message' => $exception->getMessage()];
        }

        $key = is_string($key) ? trim($key) : '';
        $cacheKey = self::cacheKey($provider, $baseUrl, $key);

        if (! $force) {
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                return ['ok' => true, 'models' => array_values(array_map('strval', $cached)), 'message' => ''];
            }
        }

        $result = $this->request($baseUrl, $key);

        if ($result['ok']) {
            $ttl = max(1, (int) config('cmf-agent.assistant.models_cache_ttl', 300));
            Cache::put($cacheKey, $result['models'], now()->addSeconds($ttl));
        }

        return $result;
    }

    /**
     * 只读缓存（不发网络请求），用于页面打开时预填下拉选项。
     *
     * @return list<string>
     */
    public function cached(string $provider, ?string $baseUrl, ?string $key): array
    {
        try {
            $baseUrl = BaseUrl::normalize($baseUrl);
        } catch (InvalidArgumentException) {
            return [];
        }

        $cached = Cache::get(self::cacheKey($provider, $baseUrl, is_string($key) ? trim($key) : ''));

        return is_array($cached) ? array_values(array_map('strval', $cached)) : [];
    }

    public static function cacheKey(string $provider, string $baseUrl, string $key): string
    {
        return 'cmf-agent:assistant:models:'.hash('sha256', $provider."\n".$baseUrl."\n".hash('sha256', $key));
    }

    /**
     * @return array{ok: bool, models: list<string>, message: string}
     */
    private function request(string $baseUrl, string $key): array
    {
        $timeout = max(1, (int) config('cmf-agent.assistant.models_timeout', 10));
        $maxBytes = max(1024, (int) config('cmf-agent.assistant.models_max_bytes', 1048576));

        try {
            $request = Http::acceptJson()
                ->timeout($timeout)
                ->connectTimeout(min(5, $timeout))
                ->withOptions([
                    'allow_redirects' => false,
                    'stream' => true,
                ]);

            if ($key !== '') {
                $request = $request->withToken($key);
            }

            $response = $request->get($baseUrl.'/models');
        } catch (ConnectionException) {
            return ['ok' => false, 'models' => [], 'message' => '无法连接到服务地址或请求超时，请检查 Base URL 与网络，或手动输入模型名。'];
        } catch (Throwable $exception) {
            return ['ok' => false, 'models' => [], 'message' => '获取模型失败（'.class_basename($exception).'），请手动输入模型名。'];
        }

        $status = $response->status();

        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'models' => [], 'message' => '认证失败（HTTP '.$status.'）：请检查 API Key 是否正确、是否有权限，或手动输入模型名。'];
        }

        if ($status >= 300 && $status < 400) {
            return ['ok' => false, 'models' => [], 'message' => '服务地址返回了重定向（HTTP '.$status.'），已拒绝跟随，请直接填写最终地址。'];
        }

        if ($status === 404) {
            return ['ok' => false, 'models' => [], 'message' => '该服务地址没有 /models 接口（HTTP 404），请手动输入模型名。'];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'models' => [], 'message' => '获取模型失败（HTTP '.$status.'），请稍后重试或手动输入模型名。'];
        }

        $body = '';

        try {
            $stream = $response->toPsrResponse()->getBody();

            while (! $stream->eof()) {
                $chunk = $stream->read(8192);

                if ($chunk === '') {
                    break;
                }

                $body .= $chunk;

                if (strlen($body) > $maxBytes) {
                    return ['ok' => false, 'models' => [], 'message' => '模型列表响应过大，已中止读取，请手动输入模型名。'];
                }
            }
        } catch (Throwable) {
            return ['ok' => false, 'models' => [], 'message' => '读取模型列表失败，请手动输入模型名。'];
        }

        $decoded = json_decode($body, true);

        if (! is_array($decoded) || ! isset($decoded['data']) || ! is_array($decoded['data'])) {
            return ['ok' => false, 'models' => [], 'message' => '服务返回的不是标准的模型列表，请手动输入模型名。'];
        }

        $models = [];

        foreach ($decoded['data'] as $item) {
            $id = is_string($item) ? $item : (is_array($item) && is_string($item['id'] ?? null) ? $item['id'] : null);

            if (! is_string($id)) {
                continue;
            }

            $id = trim($id);

            if ($id !== '') {
                $models[$id] = true;
            }
        }

        if ($models === []) {
            return ['ok' => false, 'models' => [], 'message' => '服务返回的模型列表为空，请手动输入模型名。'];
        }

        $list = array_map('strval', array_keys($models));
        sort($list);

        return ['ok' => true, 'models' => array_slice($list, 0, 500), 'message' => ''];
    }
}
