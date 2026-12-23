<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Assistant;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use InvalidArgumentException;
use Laravel\Ai\AiManager;
use Laravel\Ai\AnonymousAgent;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * 「测试连接」：用表单里的（未保存的）配置发一次最小文本请求。
 *
 * 只改运行时 config（并在 finally 里恢复原值），不写数据库；密钥只在内存中用于本次
 * 请求，不进日志、不进异常消息。失败提示只包含中文说明、HTTP 状态码或异常类名，
 * 绝不拼接异常原文（上游异常可能带请求头或响应体）。
 */
final class ConnectionTester
{
    public function __construct(private readonly AssistantSettings $settings) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, message: string}
     */
    public function test(array $input): array
    {
        $provider = (string) ($input['provider'] ?? '');
        $definition = ProviderCatalog::get($provider);

        if ($definition === null) {
            return ['ok' => false, 'message' => '不支持的提供商。'];
        }

        try {
            $baseUrl = BaseUrl::normalize((string) ($input['base_url'] ?? $definition['url']));
        } catch (InvalidArgumentException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        $model = trim((string) ($input['model'] ?? ''));

        if ($model === '') {
            $model = $definition['model'];
        }

        if ($model === '') {
            return ['ok' => false, 'message' => '请填写模型名称后再测试连接。'];
        }

        $key = $this->settings->keyFor($provider, is_string($input['api_key'] ?? null) ? $input['api_key'] : null);

        if ($key === null || $key === '') {
            return ['ok' => false, 'message' => '请先填写 API Key（或先保存密钥）再测试连接。'];
        }

        $timeout = max(1, (int) config('cmf-agent.assistant.timeout', 15));

        $original = [
            'provider' => config("ai.providers.{$provider}"),
            'packstub_provider' => config('packstub-agents.provider'),
            'failover' => config('packstub-agents.failover'),
            'models' => config("packstub-agents.models.{$provider}"),
        ];

        $manager = app(AiManager::class);

        try {
            config([
                "ai.providers.{$provider}.driver" => $definition['driver'],
                "ai.providers.{$provider}.url" => $baseUrl,
                "ai.providers.{$provider}.key" => $key,
                "ai.providers.{$provider}.models.text.default" => $model,
                'packstub-agents.provider' => $provider,
                'packstub-agents.failover' => [],
                "packstub-agents.models.{$provider}" => [
                    'auto' => ['label' => null, 'model' => $model, 'effort' => null],
                ],
            ]);

            $manager->forgetInstance($provider);

            $agent = new AnonymousAgent(
                'You are a connectivity check. Reply with the single word: OK.',
                [],
                [],
            );

            $agent->prompt('ping', [], $provider, $model, $timeout);

            return ['ok' => true, 'message' => '连接成功：'.$definition['label'].' / '.$model.' 已正常返回。'];
        } catch (InvalidApiKeyException) {
            return ['ok' => false, 'message' => '认证失败（HTTP 401）：API Key 无效或已过期，请检查后重试。'];
        } catch (InsufficientCreditsException) {
            return ['ok' => false, 'message' => '账户余额或额度不足，请检查服务商账户后重试。'];
        } catch (RateLimitedException) {
            return ['ok' => false, 'message' => '请求过于频繁（HTTP 429），请稍后重试。'];
        } catch (ProviderOverloadedException) {
            return ['ok' => false, 'message' => '服务商繁忙，请稍后重试。'];
        } catch (ProviderConnectionException) {
            return ['ok' => false, 'message' => '无法连接到服务地址或连接被中断，请检查 Base URL 与网络。'];
        } catch (ConnectionException) {
            return ['ok' => false, 'message' => '无法连接到服务地址或请求超时，请检查 Base URL 与网络。'];
        } catch (RequestException $exception) {
            $status = $exception->response->status();

            if ($status === 401 || $status === 403) {
                return ['ok' => false, 'message' => '认证失败（HTTP '.$status.'）：请检查 API Key 是否正确、是否有权限。'];
            }

            if ($status === 404) {
                return ['ok' => false, 'message' => '接口不存在（HTTP 404）：请检查 Base URL 与模型名称是否正确。'];
            }

            return ['ok' => false, 'message' => '测试失败（HTTP '.$status.'）：请检查 Base URL、模型名称与账户状态。'];
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => '测试失败（'.class_basename($exception).'）：请检查 Base URL、模型名称与网络。'];
        } finally {
            config([
                "ai.providers.{$provider}" => $original['provider'],
                'packstub-agents.provider' => $original['packstub_provider'],
                'packstub-agents.failover' => $original['failover'],
                "packstub-agents.models.{$provider}" => $original['models'],
            ]);

            $manager->forgetInstance($provider);
        }
    }
}
