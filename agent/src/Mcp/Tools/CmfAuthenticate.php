<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Mcp\Tools;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Support\CmfAgentToolCatalog;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;

final class CmfAuthenticate extends SystemTool
{
    protected string $name = 'cmf_authenticate';

    protected string $title = 'CMF authentication';

    protected string $description = 'Check the connection state or get device authorization steps. No password is ever needed.';

    protected function payload(Request $request): array
    {
        // The stock Sanctum guard resolves the bearer and switches the default
        // guard for this request, so the person is found there, not on the panel.
        $token = AgentTool::accessToken();
        $actor = auth()->user();
        $authorized = $token !== null
            && $actor instanceof Authenticatable
            && Gate::forUser($actor)->allows(AgentPlugin::MANAGE_TOKENS);

        // 有令牌但当前角色没有 Manage:AgentToken：这不是“没授权”，重新授权拿不到新东西。
        // EnforceMcpAccess 对这种请求直接回 403；这里保留同口径的兜底，绝不引导重新授权。
        if ($token !== null && $actor instanceof Authenticatable && ! $authorized) {
            return [
                'authorized' => false,
                'error' => 'insufficient_permissions',
                'next_step' => 'The token is valid but this account may not use CMF agents. Do not authorize again; ask an administrator for the required role.',
            ];
        }

        if (! $authorized) {
            return [
                'authorized' => false,
                'next_step' => 'Read the complete integration guide and run its official script.',
                'authorization' => [
                    'method' => 'device_authorization',
                    'guide_url' => ConnectInstructions::publicGuideUrl(),
                    'device_authorization_endpoint' => ConnectInstructions::deviceAuthorizationUrl(),
                    'verification_endpoint' => ConnectInstructions::verificationUrl(),
                    'token_endpoint' => ConnectInstructions::tokenUrl(),
                    'prompt' => 'Run the official script, show the URL and confirmation code to the user, then poll until approval or denial. Never ask for a password.',
                ],
            ];
        }

        return [
            'authorized' => true,
            'tool_count' => count(CmfAgentToolCatalog::available()),
            'next_step' => 'Call cmf_list_tools to verify what this user can do right now.',
            'warning' => 'Never ask for a password, cookie or token. On 401 rerun the guide script; on 403 do not sign in again — ask for the needed role.',
        ];
    }
}
