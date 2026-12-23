<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Assistant;

use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Laravel\Ai\AiManager;
use Throwable;

/**
 * 助手 LLM 设置的读写与运行时生效。
 *
 * 生效方式：把保存的 provider / base_url / model / api_key 改写进运行时 config
 *   ai.providers.<provider>.{driver,url,key,models.text.default}
 *   packstub-agents.provider / failover / models.<provider>（auto/fast/deep 都指向所选模型）
 * 然后调用 AiManager::forgetInstance($provider)，避免长驻进程或队列继续用旧实例。
 *
 * 动态 provider 不登记进 packstub-agents.platform_keys：AgentModels::applyWorkspaceKey()
 * 只会把 platform_keys 中登记的 provider 还原成平台 key，不登记就不会被覆盖。
 * 没有保存记录时 apply() 直接返回，助手保持走 config/env 的原行为。
 */
final class AssistantSettings
{
    /**
     * 设置页表单的当前值（永远不包含已保存的密钥，api_key 恒为 null）。
     *
     * @return array{provider: string, base_url: string, model: string, api_key: null}
     */
    public function values(): array
    {
        $record = $this->record();
        $catalog = ProviderCatalog::all();

        if ($record !== null && isset($catalog[$record->provider])) {
            $definition = $catalog[$record->provider];

            return [
                'provider' => $record->provider,
                'base_url' => $this->nonEmpty($record->base_url) ?? $definition['url'],
                'model' => $this->nonEmpty($record->model) ?? $definition['model'],
                'api_key' => null,
            ];
        }

        // 没有保存记录：优先展示运行时正在用的 provider（若它在本目录里），否则第一项。
        $runtime = (string) config('packstub-agents.provider', '');
        $provider = isset($catalog[$runtime]) ? $runtime : ProviderCatalog::defaultProvider();
        $definition = $catalog[$provider] ?? ['url' => '', 'model' => ''];

        return [
            'provider' => $provider,
            'base_url' => $definition['url'],
            'model' => $definition['model'],
            'api_key' => null,
        ];
    }

    /**
     * 该提供商当前是否已有可用密钥（已保存的密文可解密，或 config/env 里有 key）。
     */
    public function hasKey(?string $provider = null): bool
    {
        $provider ??= (string) ($this->values()['provider'] ?? '');

        if ($this->storedKey($provider) !== null) {
            return true;
        }

        return filled(config("ai.providers.{$provider}.key"));
    }

    /**
     * 已保存的密钥（解密后）。只在服务端内部使用，绝不返回给页面或写入日志。
     */
    public function storedKey(?string $provider = null): ?string
    {
        $record = $this->record();

        if ($record === null || ($provider !== null && $record->provider !== $provider)) {
            return null;
        }

        try {
            $key = $record->api_key;
        } catch (Throwable) {
            // 密钥无法解密（例如 APP_KEY 变更）：按“没有保存密钥”处理。
            return null;
        }

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * 解析测试/拉取模型时要用的密钥：本次输入 > 已保存的 > config/env。
     */
    public function keyFor(string $provider, ?string $input = null): ?string
    {
        $input = is_string($input) ? trim($input) : '';

        if ($input !== '') {
            return $input;
        }

        $stored = $this->storedKey($provider);

        if ($stored !== null) {
            return $stored;
        }

        $configured = config("ai.providers.{$provider}.key");

        return is_string($configured) && $configured !== '' ? $configured : null;
    }

    /**
     * 保存设置并立即生效。
     *
     * api_key 语义（密钥永远只属于保存它时的那个提供商）：
     *  - 同 provider 留空：不修改已保存的密钥；
     *  - 首次保存（无记录）留空：不写密钥，按新 provider 的 config/env 回退；
     *  - 切换 provider 且填写了新密钥：用新密钥覆盖；
     *  - 切换 provider 且留空：把已保存的密钥置 null，让新 provider 干净回退到它自己的 config/env
     *    密钥——绝不把旧厂商的密钥带到新 provider（否则它会作为 Bearer 被发往新 Base URL）。
     *    因此切走再切回原 provider 时旧密钥不会「复活」，这是预期行为。
     *
     * @param  array<string, mixed>  $input
     */
    public function save(array $input, ?Authenticatable $actor = null): AssistantSetting
    {
        $provider = (string) ($input['provider'] ?? '');
        $definition = ProviderCatalog::get($provider);

        if ($definition === null) {
            throw new InvalidArgumentException('不支持的提供商。');
        }

        $baseUrl = BaseUrl::normalize((string) ($input['base_url'] ?? $definition['url']));
        $model = trim((string) ($input['model'] ?? ''));

        if ($model === '') {
            throw new InvalidArgumentException('请填写模型名称。');
        }

        $record = $this->record() ?? new AssistantSetting;
        $previousProvider = $record->exists ? (string) $record->provider : null;
        $key = trim((string) ($input['api_key'] ?? ''));
        $switched = $previousProvider !== null && $previousProvider !== $provider;

        if ($switched && $key === '') {
            // 单例行只能存一把密钥：换了提供商又没给新密钥，就必须清掉旧密钥，
            // 否则它会随新的 provider 绑定并被发往新的 Base URL。
            $record->api_key = null;
        }

        $record->provider = $provider;
        $record->base_url = $baseUrl;
        $record->model = $model;

        if ($key !== '') {
            $record->api_key = $key;
        }

        $record->updated_by = $actor !== null ? (string) $actor->getAuthIdentifier() : null;
        $record->save();

        if ($switched) {
            // 切走后把旧 provider 在本进程里被写入的密钥还原为它自己的 config/env 值，
            // 避免同一进程内「切走再切回」时旧密钥从运行时 config 复活。
            $this->restoreBaseKey($previousProvider);
        }

        $this->apply();

        return $record;
    }

    /**
     * 清除已保存的密钥（provider / base_url / model 保留），并重新生效。
     */
    public function clearKey(?Authenticatable $actor = null): void
    {
        $record = $this->record();

        if ($record === null) {
            return;
        }

        $record->api_key = null;
        $record->updated_by = $actor !== null ? (string) $actor->getAuthIdentifier() : null;
        $record->save();

        $this->apply();
    }

    /**
     * 把已保存的设置应用到运行时 config。没有记录时什么都不做。
     * 读取失败（表尚未迁移、密钥损坏等）也按“没有记录”处理，不影响助手启动。
     */
    public function apply(): void
    {
        $record = $this->record();

        if ($record === null) {
            return;
        }

        $definition = ProviderCatalog::get($record->provider);

        if ($definition === null) {
            return;
        }

        try {
            $key = $record->api_key;
        } catch (Throwable) {
            $key = null;
        }

        $this->applyValues(
            $record->provider,
            $this->nonEmpty($record->base_url) ?? $definition['url'],
            $this->nonEmpty($record->model) ?? $definition['model'],
            is_string($key) ? $key : null,
        );
    }

    /**
     * 按给定值改写运行时 config，并丢弃该 provider 的已缓存实例。
     *
     * key 为空时不写 ai.providers.<provider>.key，让「清除密钥」后回退到 config/env。
     */
    public function applyValues(string $provider, string $baseUrl, string $model, ?string $key): void
    {
        $definition = ProviderCatalog::get($provider);

        if ($definition === null) {
            return;
        }

        $baseUrl = BaseUrl::normalize($baseUrl);

        // 首次改写前记住 config/env 里的原始 key；清除已保存密钥时还原到它（而不是保留上一次写入的明文）。
        $baseKey = $this->baseKey($provider);

        $config = [
            "ai.providers.{$provider}.driver" => $definition['driver'],
            "ai.providers.{$provider}.url" => $baseUrl,
            "ai.providers.{$provider}.models.text.default" => $model,
            'packstub-agents.provider' => $provider,
            // 动态 provider 的 failover 列表（来自 env AGENT_FAILOVER）可能指向没有密钥的
            // 其他厂商；这里清空，避免一轮对话被切到未配置的 provider 上。
            'packstub-agents.failover' => [],
            "packstub-agents.models.{$provider}" => [
                'auto' => ['label' => null, 'model' => $model, 'effort' => null],
                'fast' => ['label' => null, 'model' => $model, 'effort' => null],
                'deep' => ['label' => null, 'model' => $model, 'effort' => null],
            ],
        ];

        // key 为空（清除密钥且未重新填写）时还原为原始 config/env 值，让助手回退到环境配置。
        $config["ai.providers.{$provider}.key"] = is_string($key) && $key !== '' ? $key : $baseKey;

        config($config);

        app(AiManager::class)->forgetInstance($provider);
    }

    /**
     * 该 provider 在本进程被改写前的原始 key（存在容器里，随应用实例重建而重置）。
     */
    private function baseKey(string $provider): mixed
    {
        $storeKey = 'cmf-agent.assistant.base-keys';
        $base = app()->bound($storeKey) ? (array) app($storeKey) : [];

        if (! array_key_exists($provider, $base)) {
            $base[$provider] = config("ai.providers.{$provider}.key");
            app()->instance($storeKey, $base);
        }

        return $base[$provider];
    }

    /**
     * 把 provider 在本进程里被改写过的 key 还原为它自己的原始 config/env 值，并丢弃已缓存实例。
     * 本进程从未改写过该 provider 时什么都不做。
     */
    private function restoreBaseKey(string $provider): void
    {
        $storeKey = 'cmf-agent.assistant.base-keys';
        $base = app()->bound($storeKey) ? (array) app($storeKey) : [];

        if (! array_key_exists($provider, $base)) {
            return;
        }

        config(["ai.providers.{$provider}.key" => $base[$provider]]);

        app(AiManager::class)->forgetInstance($provider);
    }

    /**
     * 读取单行记录；表不存在或数据库不可用时返回 null（不抛异常）。
     */
    public function record(): ?AssistantSetting
    {
        try {
            return AssistantSetting::query()->orderBy('id')->first();
        } catch (Throwable) {
            return null;
        }
    }

    private function nonEmpty(?string $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }
}
