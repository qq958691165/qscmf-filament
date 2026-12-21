<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Packstub\Agents\AgentsManager;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Mcp\Tools\SystemTool;
use Throwable;

/**
 * Realtime view of the business tools the current person may use right now.
 *
 * There is intentionally no consent-time tool snapshot. Authorization names a
 * person and a client; this resolver asks the same role, tenant and tool
 * checks on every list, schema lookup and execution.
 */
final class CmfAgentToolCatalog
{
    /**
     * Every business tool the person may call right now: a short summary only.
     * The full input schema is served one tool at a time by cmf_get_tool_schema.
     *
     * @return array<string, array{name: string, title: string, description: string, readOnly: bool, annotations: array<string, mixed>}>
     */
    public static function available(): array
    {
        if (! self::mayAct()) {
            return [];
        }

        $tools = [];

        foreach (self::candidates() as $tool) {
            try {
                if (! self::eligible($tool)) {
                    continue;
                }
            } catch (Throwable) {
                // A tool that cannot establish an actor or tenant is not available now.
                continue;
            }

            $tools[$tool->name()] = [
                'name' => $tool->name(),
                'title' => $tool->title(),
                'description' => $tool->description(),
                'readOnly' => $tool->isReadOnly(),
                'annotations' => $tool->annotations(),
            ];
        }

        return $tools;
    }

    public static function find(string $name): ?AgentTool
    {
        if (! self::mayAct()) {
            return null;
        }

        foreach (self::candidates() as $tool) {
            if ($tool->name() !== $name) {
                continue;
            }

            try {
                if (! self::eligible($tool)) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }

            return $tool;
        }

        return null;
    }

    /**
     * Every business tool the server would register, resolved now: the app's
     * own CMF tools and the package's native tools. Each one is wrapped exactly
     * as the server wraps it, so refusals, logging and sanitized failures match
     * a direct call. The four fixed entry points are never candidates, so a
     * business call can never re-enter the protocol.
     *
     * @return list<AgentTool>
     */
    private static function candidates(): array
    {
        $tools = [];

        foreach (app(AgentsManager::class)->toolClasses() as $class) {
            if (! is_subclass_of($class, AgentTool::class)) {
                continue;
            }

            /** @var AgentTool $tool */
            $tool = app($class);

            if ($tool instanceof SystemTool) {
                continue;
            }

            $tools[] = ProtectedAgentTool::forExecution($tool);
        }

        return $tools;
    }

    /**
     * 固定入口的资格：包装工具走 eligibleForEntryPoint()（只看角色，令牌形态不参与），
     * CMF 自己的工具子类本来就不按令牌形态设限。
     */
    private static function eligible(AgentTool $tool): bool
    {
        return $tool instanceof ProtectedAgentTool ? $tool->eligibleForEntryPoint() : $tool->eligibleForRegistration();
    }

    private static function mayAct(): bool
    {
        $actor = auth()->user() ?? Filament::auth()->user();

        return $actor instanceof Authenticatable && Gate::forUser($actor)->allows(AgentPlugin::MANAGE_TOKENS);
    }
}
