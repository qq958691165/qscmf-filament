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

    /** @return array<string, mixed> */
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
            'prompt' => $address === null ? null : self::publicPrompt(),
            'adminPrompt' => $address === null ? null : self::adminPrompt(),
            'baseUrl' => self::baseUrl(),
            'guideUrl' => self::publicGuideUrl(),
            'scriptUrl' => self::scriptUrl(),
            'deviceAuthorizationUrl' => self::deviceAuthorizationUrl(),
            'verificationUrl' => self::verificationUrl(),
            'tokenUrl' => self::tokenUrl(),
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

    public static function publicGuideUrl(): string
    {
        return self::baseUrl().'/agent-connect';
    }

    public static function deviceAuthorizationUrl(): string
    {
        return self::baseUrl().'/'.self::oauthPath().'/device/code';
    }

    public static function verificationUrl(): string
    {
        return self::baseUrl().'/'.self::oauthPath().'/device';
    }

    public static function tokenUrl(): string
    {
        return self::baseUrl().'/'.self::oauthPath().'/token';
    }

    public static function scriptUrl(): string
    {
        return self::baseUrl().'/agent-connect/script.py';
    }

    /**
     * 公开页上交给 Agent 的完整提示词。它面向能力较弱的模型：编号步骤、逐条禁止项、
     * 明确的成功条件与错误分支。协议细节不在这里重复，只指向本页与官方脚本。
     */
    public static function publicPrompt(): string
    {
        return implode("\n", [
            '你要把当前 Agent 接入 CMF 的 MCP 服务。请严格按下面的编号步骤执行，不要跳过、不要自行发挥。',
            '1. 完整读一遍公开文档 '.self::publicGuideUrl().'，并读完官方脚本 '.self::scriptUrl().'。协议、地址、端点、工具名、参数一律以这两处为准，不要凭记忆或经验推测。',
            '2. 先检查运行环境。若没有 Python 3.10 或更高版本、或缺少文档写明的依赖，立即停下并说明具体缺什么；不要换用其他客户端、自己实现授权流程或猜一个端点。',
            '3. 只使用本页提供的那一个官方脚本和本页示例命令。不要自己写 OAuth 流程，不要占用 localhost 回调端口，不要向用户索取或复述密码、Cookie、Token。',
            '4. 运行官方脚本发起设备授权。把脚本打印的确认地址和确认码原样告诉用户，请用户在浏览器里登录本系统并确认一次。不要代替用户输入密码，不要把凭证贴进聊天。',
            '5. 等脚本轮询结束。用户拒绝或确认码过期就停止并如实报告；不要改用猜测的端点继续轮询，也不要在收到 HTTP 403 后重新发起授权。',
            '6. 授权成功后先调用 cmf_authenticate 确认连接状态，再调用 cmf_list_tools 取当前用户此刻可用的全部业务工具，完整读完这份清单再继续。',
            '7. 选定工具后先调用 cmf_get_tool_schema，按工具名取到完整入参 schema；再调用 cmf_call_tool，工具名与参数必须与 schema 完全对应。不要猜工具名或参数。',
            '8. 任何写操作前先用只读工具核对当前状态。写操作超时或结果不明时，先重新读取状态再决定是否重试，绝不盲目重复写。',
            '9. 只有 HTTP 401 才重跑官方脚本重新授权；HTTP 403 表示当前身份没有该权限，不要重新登录或换身份，向用户说明需要补充的角色或权限。',
            '10. 只有在确实拿到当前用户的工具清单、并完成双方约定的只读验证之后，才能报告接入成功。任何一步失败都报告具体步骤与原始错误信息，不要声称已经可用。',
        ]);
    }

    /**
     * 后台说明页的短提示词：只负责把 Agent 引到公开页并照做，不重复维护完整协议。
     */
    public static function adminPrompt(): string
    {
        return implode("\n", [
            '请按以下要求接入 CMF 的 Agent：',
            '1. 打开 '.self::publicGuideUrl().'，完整读完该页面及其官方示例脚本，并以它作为唯一依据执行。',
            '2. 不要猜 MCP 地址、授权地址、工具名、参数或客户端配置，不要参考其他文档，也不要自造 OAuth 回调。',
            '3. 按公开页说明申请设备授权：运行其官方脚本，把显示的确认地址与确认码告诉用户，等脚本轮询到用户确认或拒绝为止。',
            '4. 用 cmf_authenticate 与 cmf_list_tools 核对连接与工具清单，取一次工具 schema 并完成约定的只读验证后再报告成功。遇到 401 重跑脚本，遇到 403 申请权限而不是重新登录；任何情况下都不要向用户索取密码。',
        ]);
    }

    private static function oauthPath(): string
    {
        return trim((string) config('cmf-agent.oauth.path', 'oauth'), '/');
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
