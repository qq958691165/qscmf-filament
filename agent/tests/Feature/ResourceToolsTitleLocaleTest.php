<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\SanctumServiceProvider;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\WriteTestPanelProvider;
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\EnglishLabeledTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionClass;

/**
 * 标题模板 i18n 回归：操作词必须经 __() 翻译，资源标签仍取 Filament modelLabel。
 * en 下英文资源不得出现中文；zh_CN 下同一资源须输出中文操作模板。
 */
final class ResourceToolsTitleLocaleTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return array_map(static fn (string $provider): string => $provider === AdminPanelProvider::class
            ? WriteTestPanelProvider::class : $provider, [...parent::getPackageProviders($app), SanctumServiceProvider::class]);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.tool_log.enabled', false);
        $app['config']->set('cmf-agent.resource_tools', [
            'enabled' => true,
            'cache_path' => sys_get_temp_dir().'/cmf-agent-title-locale-test',
            'binding_path' => sys_get_temp_dir().'/cmf-agent-title-locale-test/tool-name-bindings.json',
            'resources' => [
                EnglishLabeledTestResource::class => ['tools' => ['list', 'get', 'create', 'update']],
            ],
            'write_tools' => [
                'enabled' => true,
                'require_explicit_scope' => true,
            ],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();

        Gate::define('viewAny', static fn (TestUser $user): bool => true);
        Gate::define('view', static fn (TestUser $user, ?object $record = null): bool => true);
        Gate::define('create', static fn (TestUser $user): bool => true);
        Gate::define('update', static fn (TestUser $user, ?object $record = null): bool => true);
    }

    public function test_english_titles_under_en_have_no_chinese_template(): void
    {
        $this->app->setLocale('en');

        $prefix = ResourceToolRegistry::toolNamePrefix(EnglishLabeledTestResource::class);
        $titles = $this->titlesBySuffix($prefix);

        $this->assertSame('List Orders', $titles['list']);
        $this->assertSame('Order detail', $titles['get']);
        $this->assertSame('Create Order', $titles['create']);
        $this->assertSame('Update Order', $titles['update']);

        foreach ($titles as $title) {
            $this->assertDoesNotMatchRegularExpression('/[\x{4e00}-\x{9fa5}]/u', $title);
        }
    }

    public function test_same_english_resource_uses_chinese_template_under_zh_cn(): void
    {
        $this->app->setLocale('zh_CN');

        $prefix = ResourceToolRegistry::toolNamePrefix(EnglishLabeledTestResource::class);
        $titles = $this->titlesBySuffix($prefix);

        $this->assertSame('Orders列表', $titles['list']);
        $this->assertSame('Order详情', $titles['get']);
        $this->assertSame('新建Order', $titles['create']);
        $this->assertSame('修改Order', $titles['update']);
    }

    /**
     * @return array<string, string>
     */
    private function titlesBySuffix(string $prefix): array
    {
        $titles = [];

        foreach (AgentPlugin::toolClasses() as $class) {
            if (! is_subclass_of($class, CmfAgentTool::class) || ! str_starts_with($class, 'Quansitech\\Cmf\\Agent\\Generated\\')) {
                continue;
            }

            $tool = app($class);
            $name = $tool->name();

            foreach (['list', 'get', 'create', 'update'] as $kind) {
                if ($name === $prefix.'_'.$kind) {
                    $titles[$kind] = $tool->title();
                }
            }
        }

        $this->assertCount(4, $titles);

        return $titles;
    }
}
