<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Packstub\Agents\Support\AgentTokens;
use Quansitech\Cmf\Agent\AgentPlugin;

/**
 * 公开接入说明页（/agent-connect）要展示的内容：可用性、MCP 地址、两种可复制文案。
 *
 * 可用性判据与面板内说明页共用一份：路由注册查三个开关，授权页
 * （AuthorizeController::show()/submit()）还多查 agent_access，所以判据是
 * "oauth.enabled && AgentPlugin::tokenPageEnabled()"，避免出现"给了地址却进不去"。
 *
 * 地址一律由部署配置拼出来（cmf-agent.public_url，缺省 app.url），绝不读访客请求的
 * Host / X-Forwarded-* / 查询参数：这个页面是拿来转发和贴给 agent 的，展示的地址必须
 * 是部署方认可的那一个。地址也不经过 AgentTokens::mcpUrl()——那里在没有租户时会把
 * {tenant} 替换成空串，公开页会拼出一个根本不存在的端点。
 */
final class ConnectInstructions
{
    /** 外部客户端现在能否真正走通 OAuth 授权。 */
    public static function enabled(): bool
    {
        return (bool) config('cmf-agent.oauth.enabled', false) && AgentPlugin::tokenPageEnabled();
    }

    /** MCP 路径是否按工作区区分（当前不承诺租户 MCP 可用性，两页均隐藏地址并提示管理员核实）。 */
    public static function tenantScoped(): bool
    {
        return str_contains(self::path(), '{tenant}');
    }

    /**
     * 两处接入说明页共用的视图数据：公开页控制器与面板内 agent-guide 页都取这一份。
     *
     * @return array{enabled: bool, tenantScoped: bool, mcpUrl: string|null, command: string|null, prompt: string|null}
     */
    public static function viewData(): array
    {
        $enabled = self::enabled();
        $tenantScoped = self::tenantScoped();
        $address = $enabled && ! $tenantScoped ? self::mcpUrl() : null;

        return [
            'enabled' => $enabled,
            'tenantScoped' => $tenantScoped,
            'mcpUrl' => $address,
            'command' => $address === null ? null : self::claudeCommand(),
            'prompt' => $address === null ? null : self::agentPrompt(),
        ];
    }

    /** 部署基准地址：显式配置优先，否则 app.url；去掉结尾斜杠。 */
    public static function baseUrl(): string
    {
        $configured = trim((string) config('cmf-agent.public_url', ''));
        $base = $configured !== '' ? $configured : (string) config('app.url', '');

        return rtrim($base, '/');
    }

    /** 公开页展示的 MCP 地址；带 {tenant} 的部署不要调用（调用方应先看 tenantScoped()）。 */
    public static function mcpUrl(): string
    {
        return self::baseUrl().'/'.self::path();
    }

    /** 客户端配置里的服务器别名，与面板说明页保持一致（不翻译）。 */
    public static function serverSlug(): string
    {
        return AgentTokens::serverSlug();
    }

    /** Claude Code 一条命令；参数按 shell 需要加引号，避免地址里的字符被 shell 解释。 */
    public static function claudeCommand(): string
    {
        return 'claude mcp add --transport http '
            .self::shellArgument(self::serverSlug()).' '
            .self::shellArgument(self::mcpUrl());
    }

    /**
     * 复制给任意 agent 的中文提示词。
     *
     * 固定按 zh_CN 渲染：这句话是贴给用户自己的中文 agent 对话的，不能跟着面板
     * locale（宿主默认 en）变成英文——用户复制走的就是这段中文。
     */
    public static function agentPrompt(): string
    {
        return trans(
            'Please add :url as an HTTP MCP server and connect with the OAuth authorization code flow (PKCE). When the consent page opens, let me check the requested read/write access and confirm once. Once the grant is done, list the tools you were allowed to use so we can confirm the connection works. If this client cannot add a server like that, tell me which settings screen to use instead.',
            ['url' => self::mcpUrl()],
            'zh_CN',
        );
    }

    private static function path(): string
    {
        return trim((string) config('packstub-agents.mcp.path', 'mcp'), '/');
    }

    /** 只在必要时加引号：普通 URL 保持原样可读，带 shell 特殊字符时整体单引号引用。 */
    private static function shellArgument(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9._:\/@%+=-]+$/', $value) === 1) {
            return $value;
        }

        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
