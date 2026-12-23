<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent;

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Sanctum\PersonalAccessToken;
use Packstub\Agents\AgentsManager;
use Packstub\Agents\Http\Middleware\AuthenticateAgent;
use Packstub\Agents\Jobs\RunAgentTurn;
use Packstub\Agents\Mcp\AgentServer;
use Packstub\Agents\Support\AgentToolLog;
use Packstub\Agents\Support\AgentTurns;
use Packstub\FilamentAgents\ChatRenderHook;
use Packstub\FilamentAgents\Pages\AgentAccess;
use Packstub\FilamentAgents\Pages\Chat;
use PDOException;
use Quansitech\Cmf\Agent\Assistant\AssistantSettings;
use Quansitech\Cmf\Agent\Http\AuthorizeMcpAccess;
use Quansitech\Cmf\Agent\Http\EnforceMcpAccess;
use Quansitech\Cmf\Agent\Http\RunGuardOnlyWhenNeeded;
use Quansitech\Cmf\Agent\Mcp\CmfAgentServer;
use Quansitech\Cmf\Agent\OAuth\ClientCredentials;
use Quansitech\Cmf\Agent\OAuth\Http\Middleware\AdvertiseOAuthChallenge;
use Quansitech\Cmf\Agent\Support\DefaultSpendingLimits;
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
        $permissions[AgentPlugin::MANAGE_ASSISTANT] ??= '管理 Agent 助手设置';
        config(['filament-shield.custom_permissions' => $permissions]);

        $this->app->afterResolving(AgentServer::class, ProtectServerTools::apply(...));

        // Point the MCP 401 at our own protected-resource metadata, whose nested path
        // follows the MCP resource path. Cleared when OAuth is off so the default
        // generic Bearer hint is used instead.
        AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(
            static function (Request $request): ?string {
                // Decide at request time so the hint follows the live config, not the
                // value that happened to be set while the provider was registering.
                if (! (bool) config('cmf-agent.oauth.enabled', false)) {
                    return null;
                }

                return url('/.well-known/oauth-protected-resource/'.trim($request->path(), '/'));
            },
        );

        // Packstub 自带 /mcp 端点；由宿主按需开启。
        $this->app->booting(function (): void {
            $this->app->scoped(AgentToolLog::class, SafeAgentToolLog::class);
            $this->app->bind(AgentTurns::class, SafeAgentTurns::class);

            if (! (bool) config('cmf-agent.enable_packstub_mcp', false)) {
                config(['packstub-agents.mcp.enabled' => false]);

                return;
            }

            $middleware = config('packstub-agents.mcp.middleware', []);

            // The four system entry points are reachable before sign-in, so the
            // stock Sanctum/authenticate-agent guards cannot run ahead of our
            // JSON-RPC aware boundary: they reject every anonymous request. They
            // stay in the chain, wrapped, because they are what resolves the
            // bearer token, switches the default guard and enters the workspace
            // for every call that does need a credential.
            $middleware = array_values(array_map(
                // A plain `throttle:max,minutes` entry would key anonymous requests
                // only by IP, sharing one bucket (and window) with /oauth/register
                // and /oauth/authorize. Route the stock MCP throttle through its
                // own named limiter so each endpoint keeps an independent counter.
                static fn (mixed $entry): mixed => is_string($entry) && preg_match('/^throttle:(\d+),(\d+)$/', $entry) === 1
                    ? 'throttle:cmf-agent-mcp'
                    : (in_array($entry, [
                        'auth:sanctum',
                        AuthenticateAgent::class,
                    ], true) ? RunGuardOnlyWhenNeeded::class.':'.$entry : $entry),
                (array) $middleware,
            ));

            if (app(AgentsManager::class)->serverClass() === AgentServer::class) {
                config(['packstub-agents.mcp.server' => CmfAgentServer::class]);
            }

            // Order matters: the 401 for a missing token must come before the
            // stock guard, which throws its own bare exception; the person
            // checks come after the guards have resolved them.
            $middleware = (bool) config('cmf-agent.oauth.enabled', false)
                ? [AdvertiseOAuthChallenge::class, AuthorizeMcpAccess::class, ...$middleware, EnforceMcpAccess::class]
                : [AuthorizeMcpAccess::class, ...$middleware, EnforceMcpAccess::class];

            config(['packstub-agents.mcp.middleware' => array_values(array_unique($middleware))]);
        });
    }

    public function boot(): void
    {
        $this->applyDefaultSpendingLimits();

        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cmf-agent');
        $this->registerChatPrestartHook();
        $this->registerTopbarAskButtonHook();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // 助手设置（后台可改的 LLM 配置）：启动时应用一次；队列 worker 是长驻进程，
        // 每个任务开始前再读一次数据库并应用，保证后台改完设置后队列任务也立即用新配置。
        $this->applyAssistantSettings();

        // 监听器必须走 applyAssistantSettings()：它带 try/catch + Log::warning。
        // 若直接调用 AssistantSettings::apply()，设置行里非法的 base_url 会让 BaseUrl::normalize()
        // 抛 InvalidArgumentException，导致宿主所有队列任务失败。
        $this->app['events']->listen(JobProcessing::class, function (): void {
            $this->applyAssistantSettings();
        });

        // Registered at boot so the cache / rate-limiter services are already bound;
        // doing it in register() can run before the cache store exists (testbench).
        $this->registerOAuthRateLimiters();

        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->reportable(self::reportAgentDatabaseFailure(...));
            }
        });

        // A backing Sanctum token being deleted directly (agent access page, manual
        // or programmatic single delete) must end the OAuth grant it backs, so the
        // refresh chain cannot resurrect it. Registered on `deleted`, i.e. only after
        // the model delete has actually succeeded: if a later `deleting` listener
        // returns false or throws, the original PAT is NOT deleted and this listener
        // never runs — so we can no longer revoke the chain while leaving the PAT
        // alive behind a removed grant (review 6223049531 item 1).
        //
        // Internal chain revocation / rotation deletes PATs through the model too,
        // but sets AuthorizationRevoker's re-entrancy guard so this listener (and only
        // this listener) is skipped; host observers and audit events still fire.
        //
        // The revoker is chain-aware and takes the same locks as refresh/replay. A
        // mass/quiet delete bypasses model events, so refresh() independently verifies
        // the backing PAT still exists — that covers the batch case this listener
        // cannot observe.
        //
        // Only a host that never installed the OAuth tables is tolerated (tokens must
        // still be deletable there). Every other failure — connection, permissions, a
        // broken linkage write — is logged and rethrown so the caller learns the grant
        // could not be revoked (the PAT itself is already gone at this point).
        PersonalAccessToken::deleting(static function (PersonalAccessToken $token): void {
            if (\Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::suppressesDeletingListener($token)) {
                return;
            }

            try {
                app(\Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::class)->prelockForDeletingPat($token);
            } catch (\Illuminate\Database\QueryException $exception) {
                if (! self::oauthSchemaMissing($exception)) {
                    throw $exception;
                }
            }
        });

        PersonalAccessToken::deleted(static function (PersonalAccessToken $token): void {
            if (\Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::suppressesDeletingListener($token)) {
                return;
            }

            try {
                app(\Quansitech\Cmf\Agent\OAuth\AuthorizationRevoker::class)->revokeChainForDeletedPat($token);
            } catch (\Illuminate\Database\QueryException $exception) {
                if (self::oauthSchemaMissing($exception)) {
                    return;
                }

                Log::error('CMF Agent: 撤销令牌对应的 OAuth 授权失败。', ['exception_type' => $exception::class]);

                throw $exception;
            } catch (Throwable $exception) {
                Log::error('CMF Agent: 撤销令牌对应的 OAuth 授权失败。', ['exception_type' => $exception::class]);

                throw $exception;
            }
        });

        // Cached routes can predate the authorization middleware or the current settings.
        $this->app['events']->listen(RouteMatched::class, static function (RouteMatched $event): void {
            $name = (string) $event->route->getName();

            // An OAuth route can survive in a cached route table after the feature is
            // switched off; refuse it at the request entry point instead.
            if (str_starts_with($name, 'cmf-agent.oauth.')) {
                abort_unless((bool) config('cmf-agent.oauth.enabled', false) && (bool) config('cmf-agent.enable_packstub_mcp', false) && (bool) config('packstub-agents.mcp.enabled', true), 404);

                return;
            }

            if ($event->route->getActionName() === AgentAccess::class) {
                // The manual token page is gone for good and has no re-enable switch: a route left
                // behind by a cached route table, an old link or a bookmark is refused outright.
                // OAuth routes are checked in the branch above and are unaffected.
                abort(404);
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

        if ((bool) config('cmf-agent.oauth.enabled', false) && (bool) config('cmf-agent.enable_packstub_mcp', false) && (bool) config('packstub-agents.mcp.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/oauth.php');
        }

        // 公开接入说明页始终注册：四个开关任一关闭时页面自己显示维护态（仍返回 200），
        // 链接可以长期转发，开关打开后刷新即可用。
        $this->loadRoutesFrom(__DIR__.'/../routes/connect.php');

        $this->publishes([
            __DIR__.'/../config/cmf-agent.php' => config_path('cmf-agent.php'),
        ], 'cmf-agent-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'cmf-agent-migrations');
    }

    /**
     * 应用后台保存的助手 LLM 设置；没有记录、表未迁移或读取失败时保持 config/env 原行为。
     */
    private function applyAssistantSettings(): void
    {
        try {
            app(AssistantSettings::class)->apply();
        } catch (Throwable $exception) {
            Log::warning('CMF Agent: 应用助手 LLM 设置失败，已保持 config/env 配置。', [
                'exception_type' => $exception::class,
            ]);
        }
    }

    /**
     * 模块级覆盖 AI 花费默认值为不限制；env 明确配置时仍按 env 生效。
     */
    private function applyDefaultSpendingLimits(): void
    {
        config([
            'packstub-agents.limits' => DefaultSpendingLimits::apply(
                (array) config('packstub-agents.limits', []),
                (array) config('cmf-agent.spend_limits', []),
            ),
        ]);
    }

    /**
     * 把首轮流式引导脚本挂到聊天页 composer.tools 槽位：脚本在首条消息发送前先请求
     * prestart 端点建会话，拿到 poll/stream 后启动轮询，发送期间即可由 /turn 触发 /stream。
     * 仅当当前面板确有该命名路由时才输出 URL，避免在未启用聊天的面板上渲染多余脚本。
     */
    private function registerChatPrestartHook(): void
    {
        FilamentView::registerRenderHook(
            ChatRenderHook::COMPOSER_TOOLS_BEFORE,
            static function (): View {
                $url = '';

                try {
                    $panel = Filament::getCurrentPanel();

                    if ($panel !== null) {
                        $routeName = 'filament.'.$panel->getId().'.packstub-agents.prestart';

                        if (Route::has($routeName)) {
                            $url = $panel->route('packstub-agents.prestart');
                        }
                    }
                } catch (Throwable) {
                    $url = '';
                }

                return view('cmf-agent::chat.prestart', ['prestartUrl' => $url]);
            },
            scopes: Chat::class,
        );
    }

    /**
     * 顶栏 CMF 助手按钮：Filament 的 SPA 导航会保留带 x-persist 的顶栏右区，
     * 服务端首屏渲染的隐藏条件不会随导航刷新。这里在同一槽位输出可响应
     * livewire:navigated 的按钮，并隐藏 vendor 在持久区内渲染的旧按钮。
     * 仅在我们自己配置了 Packstub 聊天集成的面板生效。
     */
    private function registerTopbarAskButtonHook(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
            static function (): View|string {
                $panel = Filament::getCurrentPanel();

                if ($panel === null || ! AgentPlugin::supportsPanel($panel) || ! $panel->hasPlugin(AgentPlugin::ID)) {
                    return '';
                }

                $plugin = $panel->getPlugin(AgentPlugin::ID);

                if (! $plugin instanceof AgentPlugin || ! $plugin->managesAgentPanel()) {
                    return '';
                }

                return view('cmf-agent::partials.topbar-ask');
            },
        );
    }

    private function registerOAuthRateLimiters(): void
    {
        // Token and revocation are keyed per IP + client so many clients behind one
        // address do not starve each other, while a single client cannot brute force.
        RateLimiter::for('cmf-agent-oauth-token', fn (Request $request): Limit => $this->oauthLimit($request, 'token', '60,1'));
        RateLimiter::for('cmf-agent-oauth-revoke', fn (Request $request): Limit => $this->oauthLimit($request, 'revoke', '60,1'));
        // Anonymous endpoints each get their own named bucket. Laravel's plain
        // `throttle:max,minutes` hashes guests only by IP, so /mcp, /oauth/register
        // and /oauth/authorize used to share one counter and one window.
        RateLimiter::for('cmf-agent-mcp', fn (Request $request): Limit => $this->ipLimit($request, 'mcp', '60,1'));
        RateLimiter::for('cmf-agent-oauth-authorize', fn (Request $request): Limit => $this->ipLimit($request, 'authorize', '30,1'));
        RateLimiter::for('cmf-agent-oauth-register', fn (Request $request): Limit => $this->ipLimit($request, 'register', '10,60'));
    }

    private function oauthLimit(Request $request, string $key, string $default): Limit
    {
        return $this->configuredLimit($key, $default)->by($this->requestClientKey($request));
    }

    private function ipLimit(Request $request, string $key, string $default): Limit
    {
        return $this->configuredLimit($key, $default)->by((string) $request->ip());
    }

    private function configuredLimit(string $key, string $default): Limit
    {
        $limits = (array) config('cmf-agent.oauth.rate_limits', []);
        $parts = array_map('trim', explode(',', (string) ($limits[$key] ?? $default)));
        $max = max(1, (int) ($parts[0] ?? 60));
        $decayMinutes = max(1, (int) ($parts[1] ?? 1));

        // Limit's constructor is ($key, $maxAttempts, $decaySeconds); using the named
        // constructor avoids passing the attempt count into the key slot (which would
        // silently fall back to the default 60 attempts).
        return Limit::perMinute($max, $decayMinutes);
    }

    private function requestClientKey(Request $request): string
    {
        // Same resolution the authenticator uses (Basic first), so a client cannot
        // authenticate as one id while being rate limited under a different one.
        return $request->ip().'|'.ClientCredentials::from($request)['id'];
    }

    /**
     * True only when the OAuth tables this listener touches are genuinely absent, so
     * a host that never installed the package can still delete its tokens. Any other
     * database failure (connection, permissions, broken write) must propagate.
     */
    private static function oauthSchemaMissing(\Illuminate\Database\QueryException $exception): bool
    {
        if ((bool) config('cmf-agent.oauth.enabled', false)) {
            return false;
        }

        $message = strtolower($exception->getMessage());

        foreach (['cmf_agent_oauth_tokens', 'cmf_agent_oauth_chains'] as $table) {
            if (str_contains($message, $table) && (
                str_contains($message, "doesn't exist")
                || str_contains($message, 'no such table')
                || str_contains($message, 'unknown table')
                || str_contains($message, 'base table or view not found')
                || str_contains($message, 'undefined table')
            )) {
                return true;
            }
        }

        $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());

        // MySQL 42S02 (unknown table) / PostgreSQL 42P01 (undefined_table).
        return in_array($state, ['42S02', '42P01'], true);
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
