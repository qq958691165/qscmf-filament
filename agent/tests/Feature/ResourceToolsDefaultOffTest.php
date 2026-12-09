<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AgentTablePanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\TableTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 发布阻断2回归：阶段1 资源工具默认关闭契约。
 *
 * 加载包默认配置时 resource_tools.enabled 必须是 false；即使白名单非空，未显式开启
 * 也不得生成/注册任何资源工具；只有显式开启后才生成。阶段3 write_tools 默认同样为关。
 *
 * 注意：本测试刻意不在 defineEnvironment 里覆盖 resource_tools.enabled，以便验证随包
 * 发布的默认值本身。
 */
final class ResourceToolsDefaultOffTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class
                ? AgentTablePanelProvider::class : $provider,
            parent::getPackageProviders($app),
        );
    }

    public function test_package_config_defaults_resource_tools_and_write_tools_to_off(): void
    {
        $this->assertFalse((bool) config('cmf-agent.resource_tools.enabled'));
        $this->assertFalse((bool) config('cmf-agent.resource_tools.write_tools.enabled'));

        $this->assertSame([], (new ResourceToolRegistry)->toolClasses());
        $this->assertSame([], $this->generatedClasses());
    }

    public function test_non_empty_whitelist_does_not_register_until_explicitly_enabled(): void
    {
        // 只填白名单、不显式开启：默认关闭 => 零工具。
        config(['cmf-agent.resource_tools.resources' => [
            TableTestResource::class => ['tools' => ['list', 'get']],
        ]]);
        ResourceToolRegistry::flush();

        $this->assertFalse((bool) config('cmf-agent.resource_tools.enabled'));
        $this->assertSame([], (new ResourceToolRegistry)->toolClasses());
        $this->assertSame([], $this->generatedClasses());
    }

    public function test_explicitly_enabling_registers_the_whitelisted_tools(): void
    {
        config([
            'cmf-agent.resource_tools.enabled' => true,
            'cmf-agent.resource_tools.cache_path' => sys_get_temp_dir().'/cmf-agent-default-off',
            'cmf-agent.resource_tools.binding_path' => sys_get_temp_dir().'/cmf-agent-default-off/tool-name-bindings.json',
            'cmf-agent.resource_tools.resources' => [
                TableTestResource::class => ['tools' => ['list', 'get']],
            ],
        ]);
        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();

        $prefix = ResourceToolRegistry::toolNamePrefix(TableTestResource::class);
        $names = array_map(
            static fn (string $class): string => app($class)->name(),
            (new ResourceToolRegistry)->toolClasses(),
        );

        $this->assertContains($prefix.'_list', $names);
        $this->assertContains($prefix.'_get', $names);
    }

    /** @return list<class-string> */
    private function generatedClasses(): array
    {
        return array_values(array_filter(
            AgentPlugin::toolClasses(),
            static fn (string $class): bool => str_starts_with($class, 'Quansitech\\Cmf\\Agent\\Generated\\'),
        ));
    }
}
