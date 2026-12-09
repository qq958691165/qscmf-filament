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
use Quansitech\Cmf\Agent\Tests\Fixtures\Resources\LabeledTestResource;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionClass;

/**
 * 标题中文化回归：生成的资源工具 title() 必须用资源的中文 label，
 * 绝不回退到带哈希的生成类名（此前 agent-guide 清单里出现过 Articles List Toolcc6Cbc…）。
 */
final class ResourceToolsTitleLocalizationTest extends TestCase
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

        $app["config"]->set("cmf-agent.enable_packstub_mcp", true);
        $app["config"]->set("packstub-agents.mcp.enabled", true);
        $app["config"]->set("packstub-agents.tool_log.enabled", false);

        $app["config"]->set("cmf-agent.resource_tools", [
            "enabled" => true,
            "cache_path" => sys_get_temp_dir()."/cmf-agent-title-test",
            "binding_path" => sys_get_temp_dir()."/cmf-agent-title-test/tool-name-bindings.json",
            "resources" => [
                LabeledTestResource::class => ["tools" => ["list", "get", "create", "update"]],
            ],
            "write_tools" => [
                "enabled" => true,
                "require_explicit_scope" => true,
            ],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2)."/database/migrations");
    }

    protected function setUp(): void
    {
        parent::setUp();

        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();

        Gate::define("viewAny", static fn (TestUser $user): bool => true);
        Gate::define("view", static fn (TestUser $user, ?object $record = null): bool => true);
        Gate::define("create", static fn (TestUser $user): bool => true);
        Gate::define("update", static fn (TestUser $user, ?object $record = null): bool => true);
    }

    public function test_generated_tool_titles_are_chinese_without_class_name_hash(): void
    {
        $prefix = ResourceToolRegistry::toolNamePrefix(LabeledTestResource::class);

        $titles = [];
        foreach ($this->generatedClasses() as $class) {
            $tool = app($class);
            $titles[$tool->name()] = $tool->title();
        }

        // 标题来自资源中文 label：列表用复数 label，其余用单数 label。
        $this->assertSame("样例集合列表", $titles[$prefix."_list"]);
        $this->assertSame("样例详情", $titles[$prefix."_get"]);
        $this->assertSame("新建样例", $titles[$prefix."_create"]);
        $this->assertSame("修改样例", $titles[$prefix."_update"]);

        // 绝不回退到生成类名（带 16 位哈希）。
        foreach ($titles as $title) {
            $this->assertStringNotContainsString("Tool", $title);
            $this->assertMatchesRegularExpression("/^[\x{4e00}-\x{9fa5}]+$/u", $title);
        }
    }

    public function test_tool_names_are_unchanged_by_title_localization(): void
    {
        $prefix = ResourceToolRegistry::toolNamePrefix(LabeledTestResource::class);
        $names = array_map(static fn (string $class): string => app($class)->name(), $this->generatedClasses());

        $this->assertEqualsCanonicalizing([
            $prefix."_list", $prefix."_get", $prefix."_create", $prefix."_update",
        ], $names);
    }

    public function test_read_only_annotation_survives_localization(): void
    {
        $prefix = ResourceToolRegistry::toolNamePrefix(LabeledTestResource::class);

        $this->assertTrue(app($this->toolClass($prefix."_list"))->isReadOnly());
        $this->assertTrue(app($this->toolClass($prefix."_get"))->isReadOnly());
        $this->assertFalse(app($this->toolClass($prefix."_create"))->isReadOnly());
        $this->assertFalse(app($this->toolClass($prefix."_update"))->isReadOnly());
    }

    /**
     * @return list<class-string<CmfAgentTool>>
     */
    private function generatedClasses(): array
    {
        return array_values(array_filter(
            AgentPlugin::toolClasses(),
            static fn (string $class): bool => str_starts_with($class, "Quansitech\\Cmf\\Agent\\Generated\\"),
        ));
    }

    private function toolClass(string $name): string
    {
        foreach ($this->generatedClasses() as $class) {
            if (app($class)->name() === $name) {
                return $class;
            }
        }

        $this->fail("未找到自动生成的工具：{$name}");
    }
}
