<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Packstub\Agents\Http\Middleware\AuthenticateAgent;
use Packstub\Agents\Jobs\RunAgentTurn;
use Packstub\Agents\Mcp\AgentServer;
use Packstub\Agents\Support\AgentToolLog;
use Packstub\Agents\Support\AgentTurns;
use Packstub\FilamentAgents\Pages\AgentAccess;
use PDOException;
use Quansitech\Cmf\Agent\Http\AuthorizeMcpAccess;
use Quansitech\Cmf\Agent\Support\ProtectServerTools;
use Quansitech\Cmf\Agent\Support\SafeAgentToolLog;
use Quansitech\Cmf\Agent\Support\SafeAgentTurns;
use Quansitech\Cmf\Core\Cmf;
use Throwable;

final class CmfAgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cmf-agent.php', 'cmf-agent');

        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');

        // 包内 JSON 翻译在 Filament/Packstub 之后加载，清空已解析缓存以确保覆盖 vendor 英文。
        $this->callAfterResolving('translator', static function ($translator): void {
            $translator->setLoaded([]);
        });

        Cmf::registerPlugin(AgentPlugin::class);

        $permissions = config('filament-shield.custom_permissions', []);
        $permissions[AgentPlugin::MANAGE_TOKENS] ??= '管理 Agent 授权令牌';
        config(['filament-shield.custom_permissions' => $permissions]);

        $this->app->afterResolving(AgentServer::class, ProtectServerTools::apply(...));

        // Packstub 自带 /mcp 端点；由宿主按需开启。
        $this->app->booting(function (): void {
            $this->app->scoped(AgentToolLog::class, SafeAgentToolLog::class);
            $this->app->bind(AgentTurns::class, SafeAgentTurns::class);

            if (! (bool) config('cmf-agent.enable_packstub_mcp', false)) {
                config(['packstub-agents.mcp.enabled' => false]);

                return;
            }

            $middleware = config('packstub-agents.mcp.middleware', []);
            config(['packstub-agents.mcp.middleware' => array_values(array_unique([...$middleware, AuthorizeMcpAccess::class]))]);
        });
    }

    public function boot(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->reportable(self::reportAgentDatabaseFailure(...));
            }
        });

        // Cached routes can predate the authorization middleware or the current MCP settings.
        $this->app['events']->listen(RouteMatched::class, static function (RouteMatched $event): void {
            if ($event->route->getActionName() === AgentAccess::class) {
                abort_unless(AgentPlugin::tokenPageEnabled(), 404);

                return;
            }

            if (! $event->request->isMethod('POST')) {
                return;
            }

            $path = trim((string) config('packstub-agents.mcp.path', 'mcp'), '/');
            $middleware = $event->route->middleware();

            if ($event->route->uri() !== $path && ! in_array(AuthenticateAgent::class, $middleware, true)) {
                return;
            }

            abort_unless(config('cmf-agent.enable_packstub_mcp', false) && config('packstub-agents.mcp.enabled', true), 404);
            abort_unless(in_array(AuthorizeMcpAccess::class, $middleware, true), 503);
        });

        $this->publishes([
            __DIR__.'/../config/cmf-agent.php' => config_path('cmf-agent.php'),
        ], 'cmf-agent-config');
    }

    private static function reportAgentDatabaseFailure(Throwable $exception): ?bool
    {
        // Limit this reporting override to database failures raised inside a Packstub turn.
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (! $cause instanceof PDOException) {
                continue;
            }

            foreach ($cause->getTrace() as $frame) {
                if (($frame['class'] ?? null) === RunAgentTurn::class) {
                    Log::warning('CMF Agent turn database operation failed.', ['exception_type' => $cause::class]);

                    return false;
                }
            }
        }

        return null;
    }
}
