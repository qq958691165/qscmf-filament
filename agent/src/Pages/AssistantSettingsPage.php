<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Pages;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Alignment;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant\AssistantSettings;
use Quansitech\Cmf\Agent\Assistant\BaseUrl;
use Quansitech\Cmf\Agent\Assistant\ConnectionTester;
use Quansitech\Cmf\Agent\Assistant\ModelListFetcher;
use Quansitech\Cmf\Agent\Assistant\ProviderCatalog;

/**
 * 「助手设置」页：后台管理员在这里改 CMF 后台助手使用的 LLM 提供商、Base URL、模型与 API Key。
 *
 * 权限：Manage:AgentAssistant（AgentPlugin::MANAGE_ASSISTANT）。没有该 ability 的用户看不到菜单，
 * 直接访问路由、mount 或调用任何动作都会被 abort(403)。不复用 Manage:AgentToken。
 *
 * 密钥：页面永远只显示「已配置」占位，不回显已保存的 key；保存空值表示不修改。
 * 表单数据只来自 $this->data，保存与测试连接均在服务端完成。
 */
class AssistantSettingsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 31;

    protected static ?string $slug = 'agent-assistant-settings';

    protected string $view = 'filament-panels::pages.page';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var list<string> 从服务商 /models 拉取到的模型名（仅用于下拉建议） */
    public array $modelOptions = [];

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();

        return $actor instanceof Authenticatable
            && Gate::forUser($actor)->allows(AgentPlugin::MANAGE_ASSISTANT);
    }

    public static function getNavigationGroup(): ?string
    {
        return AgentPlugin::NAVIGATION_GROUP;
    }

    public static function getNavigationLabel(): string
    {
        return __('Assistant settings');
    }

    #[Unexposed]
    public function getTitle(): string|Htmlable
    {
        return __('Assistant settings');
    }

    #[Unexposed]
    public function getSubheading(): string|Htmlable|null
    {
        return __('Choose the LLM provider the admin assistant uses. Saved changes take effect immediately for chat and queued turns.');
    }

    #[Unexposed]
    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $values = app(AssistantSettings::class)->values();

        $this->form->fill($values);
        $this->modelOptions = $this->cachedModels($values['provider'], $values['base_url']);
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('provider')
                    ->label(__('Provider'))
                    ->options(ProviderCatalog::options())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?string $state, Set $set): void {
                        $definition = ProviderCatalog::get($state);

                        if ($definition === null) {
                            return;
                        }

                        $set('base_url', $definition['url']);
                        $set('model', $definition['model']);
                        $this->modelOptions = [];

                        $this->loadModels($state, $definition['url'], $this->inputKey());
                    }),
                TextInput::make('base_url')
                    ->label(__('Base URL'))
                    ->required()
                    ->maxLength(2048)
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        try {
                            BaseUrl::normalize(is_string($value) ? $value : null);
                        } catch (InvalidArgumentException $exception) {
                            $fail($exception->getMessage());
                        }
                    })
                    ->helperText(__('Prefilled for the chosen provider and editable; required for OpenAI-compatible.'))
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (?string $state): void {
                        $this->loadModels(
                            (string) ($this->data['provider'] ?? ''),
                            (string) $state,
                            $this->inputKey(),
                        );
                    }),
                TextInput::make('api_key')
                    ->label(__('API Key'))
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->maxLength(512)
                    ->placeholder(fn (): string => $this->hasConfiguredKey() ? __('Configured') : '')
                    ->helperText(fn (): string => $this->hasConfiguredKey()
                        ? __('A key is configured. Leave blank to keep it.')
                        : __('No key configured yet.')),
                TextInput::make('model')
                    ->label(__('Model'))
                    ->required()
                    ->maxLength(255)
                    ->datalist(fn (): array => $this->modelOptions)
                    ->helperText(__('Pick a fetched model or type a model name manually.'))
                    ->suffixAction(
                        Action::make('fetchModels')
                            ->label(__('Fetch models'))
                            ->icon('heroicon-m-arrow-path')
                            ->action(fn () => $this->fetchModels()),
                    ),
            ])
            ->statePath('data');
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(__('Save'))
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                        Action::make('testConnection')
                            ->label(__('Test connection'))
                            ->icon('heroicon-m-signal')
                            ->action(fn () => $this->testConnection()),
                        Action::make('clearKey')
                            ->label(__('Clear key'))
                            ->icon('heroicon-m-trash')
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalHeading(__('Clear the saved API key?'))
                            ->modalDescription(__('The assistant will fall back to the key configured in the environment; if there is none, chat will fail until a new key is saved.'))
                            ->modalSubmitActionLabel(__('Clear key'))
                            ->action(fn () => $this->clearKey()),
                    ])
                        ->alignment(Alignment::Start)
                        ->key('form-actions'),
                ]),
        ]);
    }

    #[Exposed]
    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->rateLimited('save', 20)) {
            return;
        }

        $data = $this->form->getState();

        try {
            app(AssistantSettings::class)->save([
                'provider' => $data['provider'] ?? null,
                'base_url' => $data['base_url'] ?? null,
                'model' => $data['model'] ?? null,
                'api_key' => $data['api_key'] ?? null,
            ], Filament::auth()->user());
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->title(__('Could not save the settings'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        // 保存后表单里不再保留刚输入的密钥：回到「已配置」占位状态。
        $values = app(AssistantSettings::class)->values();
        $this->form->fill($values);

        Notification::make()
            ->title(__('Assistant settings saved'))
            ->body(__('New chat messages and queued turns will use this provider and model.'))
            ->success()
            ->send();
    }

    public function testConnection(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->rateLimited('test', 10)) {
            return;
        }

        $result = app(ConnectionTester::class)->test($this->currentInput());

        Notification::make()
            ->title($result['ok'] ? __('Connection succeeded') : __('Connection failed'))
            ->body($result['message'])
            ->{$result['ok'] ? 'success' : 'danger'}()
            ->send();
    }

    public function clearKey(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->rateLimited('clear', 10)) {
            return;
        }

        $settings = app(AssistantSettings::class);
        $settings->clearKey(Filament::auth()->user());

        $values = $settings->values();
        $this->form->fill($values);
        $this->modelOptions = $this->cachedModels($values['provider'], $values['base_url']);

        Notification::make()
            ->title(__('Saved API key cleared'))
            ->body(__('The assistant now uses the key from the environment configuration, if any.'))
            ->success()
            ->send();
    }

    /**
     * 「获取模型」：按当前表单里的 Base URL 与密钥（本次输入 > 已保存 > config/env）重新拉取
     * GET {base_url}/models，强制刷新缓存。失败时保留手动输入。
     */
    public function fetchModels(): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->rateLimited('models', 20)) {
            return;
        }

        $input = $this->currentInput();
        $provider = $input['provider'];

        if (ProviderCatalog::get($provider) === null) {
            Notification::make()
                ->title(__('Could not fetch models'))
                ->body(__('Unsupported provider.'))
                ->warning()
                ->send();

            return;
        }

        if (! BaseUrl::isValid($input['base_url'])) {
            Notification::make()
                ->title(__('Could not fetch models'))
                ->body(__('Please enter a valid Base URL first.'))
                ->warning()
                ->send();

            return;
        }

        $settings = app(AssistantSettings::class);
        $key = $settings->keyFor($provider, $input['api_key']);

        if ($key === null || $key === '') {
            Notification::make()
                ->title(__('Could not fetch models'))
                ->body(__('Please enter an API key (or save one) before fetching models.'))
                ->warning()
                ->send();

            return;
        }

        $result = app(ModelListFetcher::class)->fetch($provider, $input['base_url'], $key, force: true);

        if (! $result['ok']) {
            Notification::make()
                ->title(__('Could not fetch models'))
                ->body($result['message'])
                ->warning()
                ->send();

            return;
        }

        $this->modelOptions = $result['models'];

        Notification::make()
            ->title(__('Models fetched'))
            ->body(__('Found :count models. Pick one from the list or keep typing manually.', ['count' => count($this->modelOptions)]))
            ->success()
            ->send();
    }

    /**
     * 切换提供商或修改 Base URL 后自动拉取模型（有缓存直接用缓存）；没有可用密钥或地址时静默跳过。
     */
    private function loadModels(string $provider, string $baseUrl, ?string $keyInput): void
    {
        if (ProviderCatalog::get($provider) === null || ! BaseUrl::isValid($baseUrl)) {
            $this->modelOptions = [];

            return;
        }

        $key = app(AssistantSettings::class)->keyFor($provider, $keyInput);

        if ($key === null || $key === '') {
            $this->modelOptions = [];

            return;
        }

        $result = app(ModelListFetcher::class)->fetch($provider, $baseUrl, $key);

        if ($result['ok']) {
            $this->modelOptions = $result['models'];

            return;
        }

        $this->modelOptions = [];

        Notification::make()
            ->title(__('Could not fetch models'))
            ->body($result['message'])
            ->warning()
            ->send();
    }

    /**
     * @return list<string>
     */
    private function cachedModels(string $provider, string $baseUrl): array
    {
        if (ProviderCatalog::get($provider) === null || ! BaseUrl::isValid($baseUrl)) {
            return [];
        }

        $key = app(AssistantSettings::class)->keyFor($provider, null);

        if ($key === null || $key === '') {
            return [];
        }

        return app(ModelListFetcher::class)->cached($provider, $baseUrl, $key);
    }

    /**
     * @return array{provider: string, base_url: string, model: string, api_key: string|null}
     */
    private function currentInput(): array
    {
        return [
            'provider' => (string) ($this->data['provider'] ?? ''),
            'base_url' => (string) ($this->data['base_url'] ?? ''),
            'model' => (string) ($this->data['model'] ?? ''),
            'api_key' => is_string($this->data['api_key'] ?? null) ? $this->data['api_key'] : null,
        ];
    }

    private function inputKey(): ?string
    {
        $key = $this->data['api_key'] ?? null;

        return is_string($key) && trim($key) !== '' ? $key : null;
    }

    private function hasConfiguredKey(): bool
    {
        $provider = (string) ($this->data['provider'] ?? '');

        return $provider !== '' && app(AssistantSettings::class)->hasKey($provider);
    }

    private function rateLimited(string $bucket, int $maxPerMinute): bool
    {
        $actor = Filament::auth()->user();
        $key = 'cmf-agent:assistant:'.$bucket.':'.($actor instanceof Authenticatable ? (string) $actor->getAuthIdentifier() : 'guest');

        if (RateLimiter::tooManyAttempts($key, $maxPerMinute)) {
            Notification::make()
                ->title(__('Too many requests'))
                ->body(__('Please wait a moment and try again.'))
                ->warning()
                ->send();

            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }
}
