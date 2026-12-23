<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Assistant;

/**
 * 助手提供商目录（读取 cmf-agent.assistant.providers）。
 *
 * 每项：label（界面显示）、driver（laravel/ai 驱动名）、url（默认 Base URL）、
 * model（默认建议模型）。目录只是配置，不在代码里写死厂商。
 */
final class ProviderCatalog
{
    /**
     * @return array<string, array{label: string, driver: string, url: string, model: string}>
     */
    public static function all(): array
    {
        $providers = config('cmf-agent.assistant.providers', []);
        $normalized = [];

        foreach ((array) $providers as $key => $definition) {
            if (! is_string($key) || $key === '' || ! is_array($definition)) {
                continue;
            }

            $normalized[$key] = [
                'label' => (string) ($definition['label'] ?? $key),
                'driver' => (string) ($definition['driver'] ?? 'openai-compatible'),
                'url' => (string) ($definition['url'] ?? ''),
                'model' => (string) ($definition['model'] ?? ''),
            ];
        }

        return $normalized;
    }

    /**
     * @return array<string, string> provider key => label
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::all() as $key => $definition) {
            $options[$key] = $definition['label'];
        }

        return $options;
    }

    /**
     * @return array{label: string, driver: string, url: string, model: string}|null
     */
    public static function get(?string $key): ?array
    {
        return self::all()[(string) $key] ?? null;
    }

    public static function defaultProvider(): string
    {
        return (string) (array_key_first(self::all()) ?? '');
    }
}
