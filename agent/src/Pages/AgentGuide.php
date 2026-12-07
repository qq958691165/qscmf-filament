<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Packstub\Agents\Facades\Agents;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;

/**
 * Agent 接入说明页（只读）。
 *
 * 路由与入口仍是面板页 /admin/agent-guide，菜单名保持 "Agent setup"；正文改为与公开页
 * /agent-connect 完全一致：两者共用 ConnectInstructions::viewData() 供数、共用
 * cmf-agent::connect-guide 正文，避免复制两份内容以后漂移。
 *
 * 面板页仍走面板的登录与导航中间件，公开页仍匿名可访问；两边都不含账户数据或工具清单，
 * 因此内容一致不会放宽权限，也不会把当前用户的能力泄露给转发链接的访客。
 * 租户路径仅显示部署限制，不承诺登录面板即可取得可用地址。
 */
class AgentGuide extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'agent-guide';

    protected string $view = 'cmf-agent::agent-guide';

    /** 面板可见即可访问：正文是纯静态公开说明，不含令牌能力。 */
    public static function canAccess(): bool
    {
        return true;
    }

    public static function getNavigationGroup(): ?string
    {
        return Agents::agentAccessGroup();
    }

    public static function getNavigationLabel(): string
    {
        return __('Agent setup');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Agent setup');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('Copy one line below and hand it to your agent. It then connects to this assistant on its own and works as you, inside your role.');
    }

    /** 与 /agent-connect 共用同一份视图数据；维护态与租户态也同步降级。 */
    public function connectViewData(): array
    {
        return ConnectInstructions::viewData();
    }
}
