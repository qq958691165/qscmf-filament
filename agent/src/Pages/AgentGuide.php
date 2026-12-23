<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthChain;
use Quansitech\Cmf\Agent\OAuth\Models\OAuthToken;
use Quansitech\Cmf\Agent\OAuth\OAuthIssuer;
use Quansitech\Cmf\Agent\Support\ConnectInstructions;
use Throwable;

/**
 * Agent 接入说明页与当前账号的 OAuth 授权管理。
 *
 * 路由与入口仍是面板页 /admin/agent-guide，菜单名保持 "Agent setup"；正文改为与公开页
 * /agent-connect 完全一致：两者共用 ConnectInstructions::viewData() 供数、共用
 * cmf-agent::connect-guide 正文，避免复制两份内容以后漂移。
 *
 * 面板页在共享正文下方增加当前登录人自己的 OAuth 已授权客户端；公开页只保留共享正文，
 * 不读取账号或授权数据。租户路径仅显示部署限制，不承诺登录面板即可取得可用地址。
 */
class AgentGuide extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cpu-chip';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'agent-guide';

    protected string $view = 'cmf-agent::agent-guide';

    /** 面板登录即可访问；授权区只查询当前账号自己的链，不依赖 Manage:AgentToken。 */
    public static function canAccess(): bool
    {
        return true;
    }

    public static function getNavigationGroup(): ?string
    {
        // 与「助手设置」同属一级分组「Agent管理」。
        return AgentPlugin::NAVIGATION_GROUP;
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

    /**
     * The management view depends on the OAuth schema but the guide itself does
     * not. A host that has not published/run the migrations gets the normal
     * guide plus a local unavailable message instead of a 500.
     */
    public function authorizationSchemaAvailable(): bool
    {
        try {
            foreach ([
                'cmf_agent_oauth_chains',
                'cmf_agent_oauth_tokens',
                'cmf_agent_oauth_codes',
                'cmf_agent_oauth_clients',
                (new PersonalAccessToken)->getTable(),
            ] as $table) {
                if (! Schema::hasTable($table)) {
                    return false;
                }
            }

            return Schema::hasColumn('cmf_agent_oauth_chains', 'user_type')
                && Schema::hasColumn('cmf_agent_oauth_chains', 'user_id');
        } catch (Throwable) {
            return false;
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->authorizationQuery())
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('client_name')
                    ->label(__('Client'))
                    ->state(fn (OAuthChain $record): string => $this->clientName($record))
                    ->weight('medium'),
                TextColumn::make('callback_domain')
                    ->label(__('Callback domain'))
                    ->state(fn (OAuthChain $record): string => $this->callbackDomain($record))
                    ->color('gray'),
                TextColumn::make('created_at')
                    ->label(__('Authorized at'))
                    ->dateTime('Y-m-d H:i')
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('revoke')
                    ->label(__('Revoke'))
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->requiresConfirmation()
                    ->modalHeading(__('Revoke this authorization?'))
                    ->modalDescription(__('Every access token, refresh token, rotation, and underlying personal access token for this authorization will stop working.'))
                    ->modalSubmitActionLabel(__('Revoke'))
                    ->action(fn (OAuthChain $record) => $this->revokeAuthorization((int) $record->getKey())),
            ])
            ->emptyStateHeading(__('No authorized clients'))
            ->emptyStateDescription(__('Clients you authorize through OAuth will appear here. You can revoke one at any time.'));
    }

    /**
     * Revoke by this package's chain row id, never by a client-supplied chain id.
     * The owner-scoped locked row makes a forged Livewire payload and a request
     * from another account return a clear, non-mutating outcome.
     */
    public function revokeAuthorization(int $chainRowId): bool
    {
        $actor = Filament::auth()->user();

        if (! $actor instanceof Model || ! $this->authorizationSchemaAvailable()) {
            Notification::make()
                ->title(__('Authorization not found'))
                ->warning()
                ->send();

            return false;
        }

        $result = app(OAuthIssuer::class)->revokeAuthorizationForOwner($chainRowId, $actor);

        if ($result === null) {
            Notification::make()
                ->title(__('Authorization not found'))
                ->warning()
                ->send();

            return false;
        }

        $chain = $result['chain'];
        $revoked = $result['transitioned'];

        if ($revoked) {
            Notification::make()
                ->title(__('Authorization revoked'))
                ->success()
                ->send();

            return true;
        }

        Notification::make()
            ->title(__('Authorization is already revoked'))
            ->warning()
            ->send();

        return false;
    }

    private function authorizationQuery(): Builder
    {
        $actor = Filament::auth()->user();

        if (! $actor instanceof Model) {
            return OAuthChain::query()->whereRaw('1 = 0');
        }

        return OAuthChain::query()
            ->with(['client', 'authorizationCodes'])
            ->forMorphOwner($actor)
            ->whereNull('revoked_at')
            ->where(function (Builder $chains): void {
                $chains
                    ->whereHas('tokens', function (Builder $tokens): void {
                        $tokens
                            ->whereNull('revoked_at')
                            ->whereNotNull('access_token_id')
                            ->where(fn (Builder $expiry): Builder => $expiry
                                ->whereNull('expires_at')
                                ->orWhere('expires_at', '>', now()))
                            ->whereHas('accessToken', function (Builder $pat): void {
                                $this->constrainBackingPatToTokenOwner($pat);
                                $pat->where(fn (Builder $expiry): Builder => $expiry
                                    ->whereNull('expires_at')
                                    ->orWhere('expires_at', '>', now()));
                            });
                    })
                    ->orWhereHas('tokens', function (Builder $tokens): void {
                        $tokens
                            ->whereRefreshUsable()
                            ->whereHas('accessToken', function (Builder $pat): void {
                                $this->constrainBackingPatToTokenOwner($pat);
                            });
                    });
            });
    }

    private function constrainBackingPatToTokenOwner(Builder $pat): void
    {
        $grammar = $pat->getQuery()->getGrammar();
        $patTypeColumn = (new PersonalAccessToken)->qualifyColumn('tokenable_type');
        $tokenTypeColumn = (new OAuthToken)->qualifyColumn('user_type');
        $patType = $grammar->wrap($patTypeColumn);
        $tokenType = $grammar->wrap($tokenTypeColumn);

        match ($pat->getModel()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => $pat->whereRaw('BINARY '.$patType.' = BINARY '.$tokenType),
            'sqlite' => $pat->whereRaw($patType.' COLLATE BINARY = '.$tokenType.' COLLATE BINARY'),
            default => $pat->whereColumn($patTypeColumn, $tokenTypeColumn),
        };

        $pat->whereColumn(
            (new PersonalAccessToken)->qualifyColumn('tokenable_id'),
            (new OAuthToken)->qualifyColumn('user_id'),
        );
    }

    private function clientName(OAuthChain $chain): string
    {
        $name = trim((string) ($chain->client?->name ?? ''));

        if ($name !== '') {
            return $name;
        }

        $configured = (array) config('cmf-agent.oauth.clients', []);
        $meta = $configured[$chain->client_id] ?? null;
        $configuredName = is_array($meta) && is_string($meta['name'] ?? null)
            ? trim($meta['name'])
            : '';

        return $configuredName !== '' ? $configuredName : __('Unknown client');
    }

    private function callbackDomain(OAuthChain $chain): string
    {
        $uris = $chain->authorizationCodes
            ->pluck('redirect_uri')
            ->filter(static fn ($uri): bool => is_string($uri) && $uri !== '')
            ->values();

        if ($uris->isEmpty() && $chain->client instanceof \Quansitech\Cmf\Agent\OAuth\Models\OAuthClient) {
            $uris = collect($chain->client->redirectUris());
        }

        foreach ($uris as $uri) {
            $host = parse_url((string) $uri, PHP_URL_HOST);

            if (is_string($host) && $host !== '') {
                return strtolower($host);
            }
        }

        return __('Unknown callback domain');
    }
}
