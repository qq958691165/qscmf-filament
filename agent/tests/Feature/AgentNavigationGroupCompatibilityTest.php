<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Navigation\NavigationManager;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Pages\AssistantSettingsPage;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 宿主与插件登记导航分组的类型/顺序组合回归。
 *
 * 背景：插件若在 AgentPlugin::register()（宿主 panel() 链的 ->plugins() 处）登记「Agent管理」分组，
 * 宿主随后追加的 NavigationGroup 对象分组会排在插件之后，已登记数组首项变成字符串；
 * Filament v5 的 NavigationManager::get() 只在首项是 NavigationGroup 对象时才把对象数组映射成标签
 * 数组参与排序，于是宿主分组的显式顺序整体失效。分组登记因此推迟到面板 boot 阶段。
 *
 * 用例把宿主显式分组顺序（新闻管理 -> 权限管理）设成与菜单项注册顺序（权限管理 -> 新闻管理）相反，
 * 并以「同一面板不装 AgentPlugin」的渲染结果作为基线对照；每个面板都真实经过
 * Filament::bootCurrentPanel()（与请求期 SetUpPanel 中间件同一路径）后调用 Filament::getNavigation()。
 *
 * 末尾四个匿名登录页用例覆盖另一条边界：面板 boot 早于鉴权，插件登记分组时不得求值宿主的动态标签闭包。
 * 四个场景各自在独立进程里运行（替换测试用 AdminPanelProvider 为带登录页的独立面板）。
 */
final class AgentNavigationGroupCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    /** 宿主显式分组顺序，与 hostNavigationItems() 的注册顺序相反。 */
    private const HOST_GROUP_ORDER = ['新闻管理', '权限管理'];

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_ASSISTANT, static fn (TestUser $user): bool => in_array('manage_assistant', $user->abilities, true));
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);

        // Testbench 在执行测试方法前就构建面板，按登录用例的数据集选择独立的 Provider。
        $scenario = $this->providedData();
        if (! isset($scenario['withPlugin'], $scenario['dynamicLabel'])) {
            return $providers;
        }

        AgentNavigationLoginPanelProvider::$withPlugin = $scenario['withPlugin'];
        AgentNavigationLoginPanelProvider::$dynamicLabel = $scenario['dynamicLabel'];

        return array_map(
            static fn (string $provider): string => $provider === AdminPanelProvider::class
                ? AgentNavigationLoginPanelProvider::class
                : $provider,
            $providers,
        );
    }

    // ---------------------------------------------------------------
    // 基线：不装 AgentPlugin
    // ---------------------------------------------------------------

    public function test_baseline_without_plugin_keeps_host_object_group_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: false,
            pluginFirst: false,
            hostGroups: $this->hostObjectGroups(),
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertSame(['权限列表'], $this->itemLabels($this->groupByLabel($groups, '权限管理')));
        $this->assertSame(['新闻列表'], $this->itemLabels($this->groupByLabel($groups, '新闻管理')));
    }

    public function test_baseline_without_plugin_keeps_host_string_group_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: false,
            pluginFirst: false,
            hostGroups: self::HOST_GROUP_ORDER,
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
    }

    // ---------------------------------------------------------------
    // 宿主对象分组 + 插件
    // ---------------------------------------------------------------

    public function test_host_object_groups_registered_before_plugin_keep_baseline_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: true,
            pluginFirst: false,
            hostGroups: $this->hostObjectGroups(),
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertAgentGroup($groups);
        $this->assertHostItems($groups);
    }

    public function test_host_object_groups_registered_after_plugin_keep_baseline_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: true,
            pluginFirst: true,
            hostGroups: $this->hostObjectGroups(),
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertAgentGroup($groups);
        $this->assertHostItems($groups);
    }

    public function test_host_assoc_keyed_object_groups_registered_after_plugin_keep_baseline_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: true,
            pluginFirst: true,
            hostGroups: [
                'news' => NavigationGroup::make('新闻管理'),
                'permissions' => NavigationGroup::make('权限管理'),
            ],
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertAgentGroup($groups);
        $this->assertHostItems($groups);
    }

    // ---------------------------------------------------------------
    // 宿主字符串分组 + 插件
    // ---------------------------------------------------------------

    public function test_host_string_groups_registered_before_plugin_keep_baseline_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: true,
            pluginFirst: false,
            hostGroups: self::HOST_GROUP_ORDER,
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertAgentGroup($groups);
        $this->assertHostItems($groups);
    }

    public function test_host_string_groups_registered_after_plugin_keep_baseline_order(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: true,
            pluginFirst: true,
            hostGroups: self::HOST_GROUP_ORDER,
        );

        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertAgentGroup($groups);
        $this->assertHostItems($groups);
    }

    // ---------------------------------------------------------------
    // 重复 boot：不反复追加自身分组
    // ---------------------------------------------------------------

    #[TestWith([true], 'object groups')]
    #[TestWith([false], 'string groups')]
    public function test_repeated_panel_boot_registers_agent_group_once(bool $objects): void
    {
        $this->actingAs($this->actor(), 'web');

        $panel = Panel::make()->default()->id('admin')->path('admin')
            ->plugin(AgentPlugin::make())
            ->navigationGroups($objects ? $this->hostObjectGroups() : self::HOST_GROUP_ORDER)
            ->navigationItems($this->hostNavigationItems());

        $this->bootPanel($panel);
        $this->bootPanel($panel);

        $this->assertCount(3, $panel->getNavigationGroups());
        $groups = Filament::getNavigation();
        $this->assertSame(self::HOST_GROUP_ORDER, $this->hostGroupOrder($groups));
        $this->assertAgentGroup($groups);
        $this->assertHostItems($groups);
    }

    public function test_host_group_with_same_dynamic_label_does_not_duplicate_rendered_agent_group(): void
    {
        $this->actingAs($this->actor(), 'web');

        $groups = $this->renderPanel(
            withPlugin: true,
            pluginFirst: true,
            hostGroups: [NavigationGroup::make(static fn (): string => 'Agent管理'), ...$this->hostObjectGroups()],
        );

        $this->assertSame(['Agent管理', ...self::HOST_GROUP_ORDER], array_map(
            static fn (NavigationGroup $group): string => (string) $group->getLabel(),
            array_values($groups),
        ));
        $this->assertAgentGroup($groups);
    }

    // ---------------------------------------------------------------
    // 权限：无 Manage:AgentAssistant 时看不到助手设置且访问 403
    // ---------------------------------------------------------------

    public function test_user_without_assistant_permission_does_not_see_settings_item_or_open_page(): void
    {
        $this->actingAs($this->actor([]), 'web');

        // 真实中间件路径：SetUpPanel 中间件设置当前面板并调用 Filament::bootCurrentPanel()。
        $this->get('/admin/agent-assistant-settings')->assertForbidden();

        $this->app->forgetInstance(NavigationManager::class);
        $groups = Filament::getNavigation();

        $this->assertSame([__('Agent setup')], $this->itemLabels($this->groupByLabel($groups, 'Agent管理')));
        $this->assertFalse(AssistantSettingsPage::canAccess());
    }

    // ---------------------------------------------------------------
    // 匿名登录页：面板 boot 早于鉴权，插件登记分组不得求值宿主动态标签
    // ---------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith(['withPlugin' => false, 'dynamicLabel' => false], 'baseline static')]
    #[TestWith(['withPlugin' => false, 'dynamicLabel' => true], 'baseline dynamic')]
    #[TestWith(['withPlugin' => true, 'dynamicLabel' => false], 'plugin static')]
    #[TestWith(['withPlugin' => true, 'dynamicLabel' => true], 'plugin dynamic')]
    public function test_anonymous_login_defers_host_labels_until_authenticated_navigation(bool $withPlugin, bool $dynamicLabel): void
    {
        $response = $this->get('/admin/login');
        $this->assertSame(
            ['status' => 200, 'has_password_field' => true, 'host_label_closure_calls' => 0],
            [
                'status' => $response->status(),
                'has_password_field' => preg_match('/<input[^>]*type="password"/i', (string) $response->getContent()) === 1,
                'host_label_closure_calls' => AgentNavigationLoginPanelProvider::$labelCalls,
            ],
        );

        $user = $this->actor();
        $this->actingAs($user, 'web');
        $groups = Filament::getNavigation();
        $labels = array_map(static fn (NavigationGroup $group): string => (string) $group->getLabel(), array_values($groups));
        $suffix = $dynamicLabel ? (string) $user->getAuthIdentifier() : 'static';

        $this->assertSame(["Team B {$suffix}", "Team A {$suffix}"], array_values(array_filter(
            $labels,
            static fn (string $label): bool => str_starts_with($label, 'Team '),
        )));
        $this->assertSame($dynamicLabel, AgentNavigationLoginPanelProvider::$labelCalls > 0);
        $this->assertSame($withPlugin ? 1 : 0, count(array_keys($labels, 'Agent管理', true)));

        if ($withPlugin) {
            $this->assertAgentGroup($groups);
        }
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /**
     * 按宿主真实写法构建面板：先/后挂插件、登记宿主分组与菜单项，然后启动面板并渲染导航。
     *
     * @param  array<int|string, NavigationGroup|string>  $hostGroups
     * @return array<int|string, NavigationGroup>
     */
    private function renderPanel(bool $withPlugin, bool $pluginFirst, array $hostGroups): array
    {
        $panel = Panel::make()->default()->id('admin')->path('admin');

        if ($withPlugin && $pluginFirst) {
            $panel->plugin(AgentPlugin::make());
        }

        $panel->navigationGroups($hostGroups);
        $panel->navigationItems($this->hostNavigationItems());

        if ($withPlugin && ! $pluginFirst) {
            $panel->plugin(AgentPlugin::make());
        }

        $this->bootPanel($panel);

        return Filament::getNavigation();
    }

    /**
     * 真实走一次面板启动：重置 Filament 管理器与导航管理器后，按 SetUpPanel 中间件的同一顺序
     * 调用 setCurrentPanel() + bootCurrentPanel()，确保每次渲染都读到新面板的启动结果。
     */
    private function bootPanel(Panel $panel): void
    {
        Filament::clearResolvedInstance('filament');
        $this->app->forgetInstance('filament');
        $this->app->forgetInstance(NavigationManager::class);

        Filament::setCurrentPanel($panel);
        Filament::bootCurrentPanel();
    }

    /** @return array<int, NavigationGroup> */
    private function hostObjectGroups(): array
    {
        return [
            NavigationGroup::make('新闻管理'),
            NavigationGroup::make('权限管理'),
        ];
    }

    /**
     * 渲染结果里宿主已登记分组之间的相对顺序。
     *
     * @param  array<int|string, NavigationGroup>  $groups
     * @return list<string>
     */
    private function hostGroupOrder(array $groups): array
    {
        $labels = array_map(static fn (NavigationGroup $group): string => (string) $group->getLabel(), array_values($groups));

        return array_values(array_filter(
            $labels,
            static fn (string $label): bool => in_array($label, self::HOST_GROUP_ORDER, true),
        ));
    }

    /** @param array<int|string, NavigationGroup> $groups */
    private function assertAgentGroup(array $groups): void
    {
        $group = $this->groupByLabel($groups, 'Agent管理');

        $this->assertTrue($group->isCollapsible());
        $this->assertSame([__('Agent setup'), __('Assistant settings')], $this->itemLabels($group));
    }

    /** @param array<int|string, NavigationGroup> $groups */
    private function assertHostItems(array $groups): void
    {
        $this->assertSame(['权限列表'], $this->itemLabels($this->groupByLabel($groups, '权限管理')));
        $this->assertSame(['新闻列表'], $this->itemLabels($this->groupByLabel($groups, '新闻管理')));
    }

    /** @param array<int|string, NavigationGroup> $groups */
    private function groupByLabel(array $groups, string $label): NavigationGroup
    {
        foreach ($groups as $group) {
            if ($group instanceof NavigationGroup && (string) $group->getLabel() === $label) {
                return $group;
            }
        }

        $this->fail("导航分组「{$label}」未渲染。");
    }

    /** @return list<string> */
    private function itemLabels(NavigationGroup $group): array
    {
        return $group->getItems()
            ->map(static fn ($item): string => (string) $item->getLabel())
            ->values()
            ->all();
    }

    /** @return list<NavigationItem> */
    private function hostNavigationItems(): array
    {
        // 注册顺序为 权限管理 -> 新闻管理，与宿主显式分组顺序 HOST_GROUP_ORDER 相反。
        return [
            NavigationItem::make('权限列表')->group('权限管理')->url('/admin/host-permissions'),
            NavigationItem::make('新闻列表')->group('新闻管理')->url('/admin/host-news'),
        ];
    }

    /** @param list<string> $abilities */
    private function actor(array $abilities = ['manage_assistant']): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Navigation actor',
            'email' => 'nav-order@example.test',
            'password' => 'test-only',
            'abilities' => $abilities,
        ]);
    }
}

/**
 * 带登录页的独立测试面板：先挂插件、再由宿主追加分组（插件在前的写法）。
 *
 * 宿主动态标签依赖当前登录用户：面板 boot 早于鉴权，匿名请求里求值会拿到 null 用户。
 */
final class AgentNavigationLoginPanelProvider extends PanelProvider
{
    public static bool $withPlugin = true;

    public static bool $dynamicLabel = true;

    /** 宿主标签闭包被求值的次数。 */
    public static int $labelCalls = 0;

    public function panel(Panel $panel): Panel
    {
        $panel = $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->middleware(['web']);

        if (static::$withPlugin) {
            $panel->plugin(AgentPlugin::make());
        }

        $teamA = self::teamLabel('A');
        $teamB = self::teamLabel('B');

        // 宿主显式分组顺序 B -> A，与菜单项注册顺序 A -> B 相反。
        return $panel
            ->navigationGroups([NavigationGroup::make($teamB), NavigationGroup::make($teamA)])
            ->navigationItems([
                NavigationItem::make('团队A成员')->group($teamA)->url('/admin/team-a'),
                NavigationItem::make('团队B成员')->group($teamB)->url('/admin/team-b'),
            ]);
    }

    private static function teamLabel(string $team): string|\Closure
    {
        if (! self::$dynamicLabel) {
            return "Team {$team} static";
        }

        return static function () use ($team): string {
            self::$labelCalls++;

            return "Team {$team} ".Filament::auth()->user()->getAuthIdentifier();
        };
    }
}
