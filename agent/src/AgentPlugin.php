<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Packstub\Agents\Facades\Agents;
use Packstub\FilamentAgents\AgentsPlugin;
use Quansitech\Cmf\Agent\Pages\AgentGuide;
use Quansitech\Cmf\Agent\Pages\AssistantSettingsPage;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Support\DiscoveredAgentTools;
use Throwable;

/**
 * 把 Packstub 的后台助手挂到 CMF 面板。
 *
 * 模块通过 Cmf::registerPlugin() 登记，CmfPanelProvider 构建面板时自动挂载；
 * 宿主不需要修改 AdminPanelProvider。
 */
final class AgentPlugin implements Plugin
{
    public const ID = 'cmf-agent';

    public const MANAGE_TOKENS = 'Manage:AgentToken';

    /**
     * 「助手设置」页（LLM 提供商 / Base URL / 模型 / API Key）的专用 ability。
     *
     * 与 MANAGE_TOKENS 分开：能管理 OAuth 令牌不等于能改助手运行所用的模型与密钥。
     * 无此 ability 时菜单不显示、路由与所有动作 403。
     */
    public const MANAGE_ASSISTANT = 'Manage:AgentAssistant';

    /** 一级导航分组名：「Agent 接入」与「助手设置」都挂在它下面。 */
    public const NAVIGATION_GROUP = 'Agent管理';

    /**
     * 已移除的手动令牌页专用 ability（保留常量仅作恒假的兜底钉子）。
     *
     * 手动令牌页（vendor Agent access）不再注册到面板，也不提供任何恢复开关；本 ability
     * 永远拒绝，并被钉成共享 ability，让残留的旧路由 / 旧 Livewire 快照都拿不到权限——
     * vendor 的 Agents::allows(null) 会无条件放行，必须有这样一个恒假 ability 顶住空档。
     *
     * OAuth consent 仍直接检查 MANAGE_TOKENS，与本 ability 无关，不要混用。
     */
    public const MANUAL_TOKEN_PAGE = 'Manage:AgentToken:Manual';

    /** Whether this plugin instance configured the panel's Packstub chat integration. */
    private bool $managesPanel = false;

    /** 重复启动面板时按实例身份识别插件自己的对象分组。 */
    private ?NavigationGroup $navigationGroup = null;

    public static function make(): static
    {
        return app(self::class);
    }

    public function getId(): string
    {
        return self::ID;
    }

    /** Whether this plugin instance configured the panel's Packstub chat integration. */
    public function managesAgentPanel(): bool
    {
        return $this->managesPanel;
    }

    public function register(Panel $panel): void
    {
        if (! self::supportsPanel($panel) || $panel->hasPlugin('packstub-agents')) {
            return;
        }

        $this->managesPanel = true;

        $panel->plugin(AgentsPlugin::make()
            ->name(config('cmf-agent.name'))
            ->agent(Assistant::class)
            // 注册发生在面板资源 discover 之前（plugins 先于 discoverResources），
            // 此时按白名单预生成工具类进入工具表；最终可见性由 shouldRegister() 的面板成员校验兜底。
            ->tools(self::toolClasses($panel, allowUndiscoveredPanel: true))
            ->chat(driver: config('cmf-agent.driver'))
            ->authorizeUsing(static function (string $ability): bool {
                $actor = Filament::auth()->user();

                if (! $actor instanceof Authenticatable) {
                    return false;
                }

                // 手动令牌页已移除：该 ability 恒拒，即使持有 Manage:AgentToken。
                if ($ability === self::MANUAL_TOKEN_PAGE) {
                    return false;
                }

                if ($ability === self::MANAGE_TOKENS
                    && ! (self::tokenPageEnabled() && method_exists($actor, 'createToken'))) {
                    return false;
                }

                return self::actorMay($actor, $ability);
            })
            // 手动令牌页不再注册（也没有恢复开关）：手造个人令牌的入口一律不下发。
            ->agentAccess(false));

        // Agent 接入说明页：面板可见即可访问（纯静态说明），不挂 Manage:AgentToken 门槛。
        // 本页是面板唯一的对外接入入口，不提供任何造令牌 UI。
        // 助手设置页：独立 ability（Manage:AgentAssistant）保护，未授权用户不注册菜单项且 403。
        $panel->pages([AgentGuide::class, AssistantSettingsPage::class]);

        // 一级分组「Agent管理」的登记放在 boot()：register() 发生在面板构建中途（宿主 panel() 链的
        // ->plugins() 处），此时宿主稍后才追加的分组尚未登记；若此时登记，插件分组会占住已登记数组的
        // 索引 0，宿主随后追加的 NavigationGroup 对象分组在 Filament 导航排序里会失去显式顺序。
        // boot() 在宿主 panel() 链全部完成后才执行，届时再按宿主已登记分组的实际类型追加。

        // 首轮流式辅助端点：sync 驱动下，前端在第一条消息发送前先建会话，拿到该会话的
        // poll / stream 地址，从而复用「后续轮次」已可用的并行轮询 + EventSource 流式路径。
        // 注册在面板的 authenticatedTenantRoutes 组内，与 packstub 的 chat 端点同组同鉴权。
        $panel->authenticatedTenantRoutes(static function (): void {
            require __DIR__.'/../routes/prestart.php';
        });

        // Packstub 不注册手动令牌页时会把共享 ability 留空，而 Agents::allows(null) 无条件放行，
        // 残留的旧 Livewire 组件就会对任何面板用户可用。这里无条件把共享 ability 钉在恒拒的
        // MANUAL_TOKEN_PAGE 上，缓存路由与旧快照都拿不到权限。OAuth consent 直接检查
        // MANAGE_TOKENS，不受此 pin 影响。
        Agents::agentAccess(self::MANUAL_TOKEN_PAGE, null);

        // 阻断3：面板资源 discover 完成后（boot 阶段），按“严格交集”重设工具清单。
        // 注册期面板资源尚不可见，只能按白名单早绑定；这里在资源就绪后收敛一次，
        // 保证聊天/后台页面的工具清单与面板实际资源一致，且同名候选不再让面板内工具被挤掉。
        $panel->bootUsing(static function (Panel $booted): void {
            if (! self::supportsPanel($booted)) {
                return;
            }

            try {
                Agents::useTools(self::toolClasses($booted));
            } catch (Throwable $exception) {
                Log::warning('CMF 面板启动时重设工具清单失败，已保留注册期清单。', [
                    'exception_type' => $exception::class,
                ]);
            }
        });
    }

    /**
     * 令牌体系总开关是否打开（agent_access + 两个 MCP 开关）。
     *
     * 名字沿用旧称：OAuth 授权端点与 consent 页用它做 404 兜底，Agent 接入说明页也用它
     * 决定是否显示接入步骤。手动令牌页本身已移除，与本方法无关。
     */
    /**
     * 判定一个 actor 是否拥有工具所需的粗粒度 ability。
     *
     * read/write 是能力位（宿主常不定义对应 Gate）：宿主未显式定义时，已认证 actor 视为可过，
     * 真正把关仍由每资源 create/update/viewAny/view Gate 与业务 Policy 承担；访问令牌只证明身份，
     * 不再携带 read/write 能力或 tool:{name} 逐工具授权（已按已确认方案取消）。
     * 宿主显式定义了对应 Gate 时，必须以宿主结果为准。
     */
    private static function actorMay(Authenticatable $actor, string $ability): bool
    {
        $gate = Gate::forUser($actor);

        if (in_array($ability, ['read', 'write'], true) && ! $gate->has($ability)) {
            return true;
        }

        return $gate->allows($ability);
    }

    public static function tokenPageEnabled(): bool
    {
        return config('cmf-agent.agent_access', true)
            && config('cmf-agent.enable_packstub_mcp', false)
            && config('packstub-agents.mcp.enabled', true);
    }

    /**
     * 面板启动阶段（请求期由 SetUpPanel 中间件调用 Filament::bootCurrentPanel() 触发）登记导航分组。
     */
    public function boot(Panel $panel): void
    {
        if (! $this->managesPanel || ! self::supportsPanel($panel)) {
            return;
        }

        $this->registerNavigationGroup($panel);
    }

    /**
     * 登记一级分组「Agent管理」。
     *
     * 必须在面板配置全部完成后的 boot 阶段执行：此时宿主在 panel() 链里追加的分组已经就位，插件分组
     * 追加在宿主已登记分组之后，不改变宿主已登记分组之间的相对顺序（宿主分组排序与未装插件时一致）。
     *
     * 登记形式必须跟随宿主已登记分组的实际类型：Filament v5 的 NavigationManager::get() 只在已登记
     * 分组首项是 NavigationGroup 对象时，才把对象数组映射成标签数组参与排序（array_search）；首项是
     * 字符串时该分支被跳过，宿主对象分组的标签在 array_search 里全部落空，权重退化为未登记分组，
     * 宿主的显式分组顺序随之失效。宿主先以 NavigationGroup 对象登记、插件追加字符串还会直接抛
     * TypeError。因此首项是 NavigationGroup 对象时登记 NavigationGroup::make(self::NAVIGATION_GROUP)，
     * 否则（首项为字符串或宿主尚未登记分组）登记字符串。
     * 两种登记都不显式设置可折叠，沿用 Panel 默认 hasCollapsibleNavigationGroups=true；分组不设图标
     * （Filament 不允许分组与其菜单项同时带图标，菜单项各自已有图标）。
     */
    private function registerNavigationGroup(Panel $panel): void
    {
        $registeredGroups = $panel->getNavigationGroups();

        // 面板 boot 早于鉴权，不能为去重求值宿主可能依赖登录用户的动态标签。
        // 只比较字符串或自身对象的身份；同名对象由 Filament 在渲染时优先匹配宿主分组。
        $group = Arr::first($registeredGroups) instanceof NavigationGroup
            ? ($this->navigationGroup ??= NavigationGroup::make(self::NAVIGATION_GROUP))
            : self::NAVIGATION_GROUP;

        if (! in_array($group, $registeredGroups, true)) {
            $panel->navigationGroups([$group]);
        }
    }

    /**
     * 合并三路工具来源：
     *   1. 宿主 config('cmf-agent.tools') 显式配置的工具；
     *   2. 其它 Composer 包通过 extra.cmf-agent.tools 自动发现的工具；
     *   3. 由 Filament Resource 自动生成的只读工具（config('cmf-agent.resource_tools') 白名单）。
     *
     * 去重优先级（阻断4，与阶段约定一致）：宿主显式配置 > 自动发现 > Resource 生成。
     * 自动发现里无效或损坏的声明只记录日志并跳过，避免影响后台面板启动；宿主显式配置的错误
     * 仍然抛出异常，便于开发期发现。
     *
     * @param  bool  $allowUndiscoveredPanel  注册早期（面板资源尚未 discover）时允许按白名单生成。
     * @return list<class-string<CmfAgentTool>>
     */
    public static function toolClasses(?Panel $panel = null, bool $allowUndiscoveredPanel = false): array
    {
        /** @var list<class-string<CmfAgentTool>> $discovered */
        $discovered = [];

        foreach (DiscoveredAgentTools::discover() as $tool) {
            if (! self::isCmfTool($tool)) {
                Log::warning('已跳过无效的 CMF 后台助手工具声明。', [
                    'tool' => $tool,
                    'source' => is_string($tool) ? DiscoveredAgentTools::origin($tool) : null,
                ]);

                continue;
            }

            $discovered[] = $tool;
        }

        /** @var list<class-string<CmfAgentTool>> $configured */
        $configured = [];

        foreach ((array) config('cmf-agent.tools', []) as $tool) {
            if (! self::isCmfTool($tool)) {
                throw new InvalidArgumentException('CMF 后台助手工具必须是 CmfAgentTool 的子类：'.(is_string($tool) ? $tool : get_debug_type($tool)));
            }

            $configured[] = $tool;
        }

        /** @var list<class-string<CmfAgentTool>> $generated */
        $generated = [];

        foreach (self::generatedResourceTools($panel, $allowUndiscoveredPanel) as $tool) {
            if (! self::isCmfTool($tool)) {
                Log::warning('已跳过无效的 CMF 资源工具生成结果。', ['tool' => $tool]);

                continue;
            }

            $generated[] = $tool;
        }

        return self::rejectDuplicateToolNames($discovered, $configured, $generated);
    }

    /**
     * 取 Filament Resource 自动生成的只读工具类名。生成失败不影响面板启动。
     *
     * @return list<class-string<CmfAgentTool>>
     */
    private static function generatedResourceTools(?Panel $panel, bool $allowUndiscoveredPanel): array
    {
        try {
            return ResourceToolRegistry::make($panel)->toolClasses($allowUndiscoveredPanel);
        } catch (Throwable $exception) {
            // 单资源/单工具失败已由 ResourceToolRegistry 内部逐项隔离；走到这里说明是
            // 生成链路的整体性异常，只记录而不让面板启动失败。
            Log::warning('CMF 资源工具整体生成失败，已跳过（单资源异常已在 Registry 内隔离）。', ['exception_type' => $exception::class]);

            return [];
        }
    }

    /**
     * 按 MCP 工具名去重，保留首个有效声明（宿主配置 > 自动发现 > Resource 生成）。
     *
     * 第七轮起：ResourceToolRegistry 已为每个资源分配绑定资源类的稳定工具名前缀；若两个不同资源类
     * 得到相同前缀（哈希碰撞）则整组拒绝注册并记录日志，绝不生成同名工具给不同资源，因此生成工具不再重名。
     * 这里保留“生成工具之间同名全部保留”的兜底分支，仅用于极端情况不丢失候选（请求期 shouldRegister()
     * 仍按面板成员二次裁剪）。
     *
     * @param  list<class-string<CmfAgentTool>>  $discovered
     * @param  list<class-string<CmfAgentTool>>  $configured
     * @param  list<class-string<CmfAgentTool>>  $generated
     * @return list<class-string<CmfAgentTool>>
     */
    private static function rejectDuplicateToolNames(array $discovered, array $configured, array $generated = []): array
    {
        $tools = [];
        /** @var array<string, class-string<CmfAgentTool>> $ownerNames 手写（配置/发现）工具占用的名字 */
        $ownerNames = [];
        /** @var array<string, class-string<CmfAgentTool>> $generatedNames 生成工具已出现过的名字（仅记录） */
        $generatedNames = [];

        // 先处理手写来源：宿主配置 > 自动发现，同名只保留首个。
        foreach (array_values(array_unique([...$configured, ...$discovered])) as $tool) {
            $explicit = in_array($tool, $configured, true);
            $source = $explicit ? 'config' : (DiscoveredAgentTools::origin($tool) ?? 'discovery');

            try {
                $name = app($tool)->name();
            } catch (Throwable $exception) {
                if ($explicit) {
                    throw new InvalidArgumentException('无法初始化配置中的 CMF 后台助手工具：'.$tool, previous: $exception);
                }

                Log::warning('已跳过无法初始化的 CMF 后台助手工具。', [
                    'tool' => $tool,
                    'source' => $source,
                    'exception_type' => $exception::class,
                ]);

                continue;
            }

            if (isset($ownerNames[$name])) {
                Log::warning('CMF 后台助手工具名重复，已保留首次声明。', [
                    'tool' => $tool,
                    'duplicate_of' => $ownerNames[$name],
                    'name' => $name,
                    'source' => $source,
                ]);

                continue;
            }

            $ownerNames[$name] = $tool;
            $tools[] = $tool;
        }

        // 再处理生成工具：与手写工具同名时让位（生成优先级最低）；生成工具之间同名一律保留。
        foreach (array_values(array_unique($generated)) as $tool) {
            try {
                $name = app($tool)->name();
            } catch (Throwable $exception) {
                Log::warning('已跳过无法初始化的 CMF 资源生成工具。', [
                    'tool' => $tool,
                    'exception_type' => $exception::class,
                ]);

                continue;
            }

            if (isset($ownerNames[$name])) {
                Log::warning('CMF 后台助手工具名与手写工具重复，生成工具已让位。', [
                    'tool' => $tool,
                    'name' => $name,
                    'owner' => $ownerNames[$name],
                ]);

                continue;
            }

            if (isset($generatedNames[$name])) {
                Log::info('同一面板存在同名资源工具候选，均保留，请求期按面板成员裁剪。', [
                    'tool' => $tool,
                    'name' => $name,
                    'also' => $generatedNames[$name],
                ]);
            } else {
                $generatedNames[$name] = $tool;
            }

            $tools[] = $tool;
        }

        /** @var list<class-string<CmfAgentTool>> */
        return $tools;
    }

    private static function isCmfTool(mixed $tool): bool
    {
        if (! is_string($tool) || $tool === '') {
            return false;
        }

        try {
            return class_exists($tool) && is_a($tool, CmfAgentTool::class, true);
        } catch (Throwable) {
            return false;
        }
    }

    public static function supportsPanel(Panel $panel): bool
    {
        return $panel->getId() === config('cmf-agent.panel') && ! $panel->hasTenancy();
    }
}
