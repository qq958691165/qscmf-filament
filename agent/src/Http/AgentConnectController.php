<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http;

use Illuminate\Http\Response;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;

/**
 * 公开接入说明页（GET /agent-connect）。
 *
 * 面向"人不在后台里"的场景：说明页要能直接转发给同事，或把一句话贴给自己的 agent。
 * 因此这个路由不挂面板、不挂 auth、不挂 session，只用部署配置渲染公开信息：
 * MCP 地址、Claude Code 一条命令、给 agent 的中文提示词。面板内 /admin/agent-guide
 * 复用同一份视图数据与共享正文，两处内容不会漂移。
 *
 * 四个开关任一关闭时仍返回 200，只显示维护态：链接可以长期转发，开启后刷新即可用。
 * 地址带 {tenant}（按工作区区分）时不展示地址与复制文案，让访客登录后台取。
 *
 * noindex + no-store：这页是给知道链接的人直接打开的，不该被搜索引擎收录；开关状态
 * 变化必须立刻生效，所以不让浏览器或中间层缓存。
 */
final class AgentConnectController
{
    public function __invoke(): Response
    {
        return response()
            ->view('cmf-agent::agent-connect', ConnectInstructions::viewData())
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'no-store');
    }
}
