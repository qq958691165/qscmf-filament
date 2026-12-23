<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Laravel\Ai\AiManager;
use Livewire\Livewire;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant\AssistantSetting;
use Quansitech\Cmf\Agent\Assistant\AssistantSettings;
use Quansitech\Cmf\Agent\Assistant\ConnectionTester;
use Quansitech\Cmf\Agent\Pages\AgentGuide;
use Quansitech\Cmf\Agent\Pages\AssistantSettingsPage;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionProperty;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 「助手设置」页：菜单分组与权限、保存落库与运行时 config 改写、密钥加密不回显、
 * 清除密钥、无记录时保持原行为、队列任务重新应用、测试连接成功/失败脱敏。
 */
final class AssistantSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private const string DASHSCOPE_URL = 'https://dashscope.aliyuncs.com/compatible-mode/v1';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('ai.default', 'openai');
        $app['config']->set('ai.providers', [
            'openai' => ['driver' => 'openai', 'key' => 'env-openai-key', 'url' => 'https://api.openai.com/v1'],
        ]);
        $app['config']->set('packstub-agents.provider', 'openai');
        $app['config']->set('packstub-agents.failover', []);
        $app['config']->set('packstub-agents.models', [
            'openai' => ['auto' => ['label' => null, 'model' => 'gpt-env', 'effort' => null]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_ASSISTANT, static fn (TestUser $user): bool => in_array('manage_assistant', $user->abilities, true));
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    // ---------------------------------------------------------------
    // 菜单分组与权限
    // ---------------------------------------------------------------

    public function test_agent_management_group_holds_agent_guide_and_assistant_settings(): void
    {
        $this->actingAs($this->actor('nav-admin@example.test', ['manage_assistant']), 'web');
        // 「Agent管理」分组在面板 boot 阶段登记（与请求期 SetUpPanel 中间件同一路径）。
        Filament::bootCurrentPanel();

        $this->assertSame('Agent管理', AgentPlugin::NAVIGATION_GROUP);
        $this->assertSame('Agent管理', AgentGuide::getNavigationGroup());
        $this->assertSame('Agent管理', AssistantSettingsPage::getNavigationGroup());

        $group = $this->navigationGroup('Agent管理');
        $this->assertNotNull($group);
        $this->assertTrue($group->isCollapsible());

        $labels = $group->getItems()->map(static fn ($item): string => (string) $item->getLabel())->values()->all();
        $this->assertSame([__('Agent setup'), __('Assistant settings')], $labels);
    }

    public function test_agent_management_group_is_added_without_dropping_host_groups(): void
    {
        Filament::getPanel('admin')->navigationGroups(['新闻管理', '权限管理']);
        $this->actingAs($this->actor('nav-host@example.test', ['manage_assistant']), 'web');
        // 宿主分组登记完成后再启动面板，插件在 boot 阶段追加「Agent管理」分组。
        Filament::bootCurrentPanel();

        $registered = app(\Filament\Navigation\NavigationManager::class)->getNavigationGroups();
        $this->assertContains('新闻管理', $registered);
        $this->assertContains('权限管理', $registered);
        $this->assertContains('Agent管理', $registered);

        // 宿主用字符串登记分组、插件也登记字符串分组时，导航渲染不抛 TypeError。
        $labels = array_map(static fn (NavigationGroup $group): string => (string) $group->getLabel(), Filament::getNavigation());

        $this->assertContains('Agent管理', $labels);
    }

    public function test_user_without_permission_cannot_see_menu_or_open_the_page(): void
    {
        $this->actingAs($this->actor('plain@example.test'), 'web');
        Filament::bootCurrentPanel();

        $group = $this->navigationGroup('Agent管理');
        $this->assertNotNull($group);
        $this->assertSame([__('Agent setup')], $group->getItems()->map(static fn ($item): string => (string) $item->getLabel())->values()->all());

        $this->assertFalse(AssistantSettingsPage::canAccess());
        $this->get('/admin/agent-assistant-settings')->assertForbidden();
        Livewire::test(AssistantSettingsPage::class)->assertForbidden();

        // Agent 接入说明页仍然对面板登录用户开放。
        $this->get('/admin/agent-guide')->assertOk();
    }

    public function test_manage_tokens_alone_does_not_grant_assistant_settings(): void
    {
        $this->actingAs($this->actor('tokens-only@example.test', ['manage_agent_tokens']), 'web');

        $this->assertFalse(AssistantSettingsPage::canAccess());
        $this->get('/admin/agent-assistant-settings')->assertForbidden();
    }

    public function test_page_actions_are_forbidden_without_ability(): void
    {
        $this->actingAs($this->actor('actions@example.test', ['manage_agent_tokens']), 'web');
        Http::fake();

        $page = new AssistantSettingsPage;

        foreach (['save', 'testConnection', 'clearKey', 'fetchModels'] as $method) {
            try {
                $page->{$method}();
                $this->fail('Expected 403 from '.$method.'().');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }

        Http::assertNothingSent();
    }

    public function test_authorized_user_can_open_the_page_without_seeing_any_saved_key(): void
    {
        $this->actingAs($this->actor('authorized@example.test', ['manage_assistant']), 'web');

        $this->assertTrue(AssistantSettingsPage::canAccess());
        $this->get('/admin/agent-assistant-settings')->assertOk()->assertSee(__('Assistant settings'));

        Livewire::test(AssistantSettingsPage::class)
            ->assertOk()
            ->assertSet('data.provider', 'deepseek')
            ->assertSet('data.base_url', 'https://api.deepseek.com/v1')
            ->assertSet('data.model', 'deepseek-chat')
            ->assertSet('data.api_key', null);
    }

    // ---------------------------------------------------------------
    // 保存、加密与运行时生效
    // ---------------------------------------------------------------

    public function test_saving_encrypts_the_key_and_rewrites_runtime_config(): void
    {
        $secret = 'sk-test-plain-secret-0001';
        $this->actingAs($this->actor('save@example.test', ['manage_assistant']), 'web');

        $manager = app(AiManager::class);
        $this->primeInstance($manager, 'dashscope');

        $component = Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'))
            ->assertDontSee($secret);

        // 保存后表单不再保留密钥。
        $this->assertEmpty($component->get('data.api_key'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame('dashscope', $row->provider);
        $this->assertSame(self::DASHSCOPE_URL, $row->base_url);
        $this->assertSame('qwen-max', $row->model);
        $this->assertSame('1', $row->updated_by);
        $this->assertSame($secret, $row->api_key);
        $this->assertArrayNotHasKey('api_key', $row->toArray());

        // 密文落库：原始列不等于明文，也不包含明文，且能用应用密钥解密回来。
        $raw = (string) DB::table('cmf_agent_assistant_settings')->value('api_key');
        $this->assertNotSame('', $raw);
        $this->assertNotSame($secret, $raw);
        $this->assertStringNotContainsString($secret, $raw);
        $this->assertSame($secret, Crypt::decryptString($raw));

        // 运行时 config 已改写为所选提供商与模型。
        $this->assertSame('openai-compatible', config('ai.providers.dashscope.driver'));
        $this->assertSame(self::DASHSCOPE_URL, config('ai.providers.dashscope.url'));
        $this->assertSame($secret, config('ai.providers.dashscope.key'));
        $this->assertSame('qwen-max', config('ai.providers.dashscope.models.text.default'));
        $this->assertSame('dashscope', config('packstub-agents.provider'));
        $this->assertSame([], config('packstub-agents.failover'));
        $this->assertSame('qwen-max', config('packstub-agents.models.dashscope.auto.model'));
        $this->assertSame('qwen-max', config('packstub-agents.models.dashscope.fast.model'));
        $this->assertSame('qwen-max', config('packstub-agents.models.dashscope.deep.model'));

        // 动态 provider 不登记进 platform_keys（否则 AgentModels 会把它还原成平台 key）。
        $this->assertArrayNotHasKey('dashscope', (array) config('packstub-agents.platform_keys', []));

        // 旧实例被丢弃，下一次取用会按新配置重建。
        $this->assertArrayNotHasKey('dashscope', $this->managerInstances($manager));
    }

    public function test_saving_with_blank_key_keeps_the_existing_secret(): void
    {
        $secret = 'sk-keep-existing-0002';
        $this->actingAs($this->actor('keep@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', $secret)
            ->call('save');

        $reopened = Livewire::test(AssistantSettingsPage::class)
            ->assertSet('data.provider', 'dashscope')
            ->assertSet('data.api_key', null)
            ->assertSee(__('Configured'));

        $reopened
            ->set('data.model', 'qwen-turbo')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame('qwen-turbo', $row->model);
        $this->assertSame($secret, $row->api_key);
        $this->assertSame($secret, config('ai.providers.dashscope.key'));
    }

    public function test_clear_key_removes_the_saved_secret_and_restores_environment_key(): void
    {
        $this->actingAs($this->actor('clear@example.test', ['manage_assistant']), 'web');

        config(['ai.providers.dashscope.key' => 'env-dashscope-key']);

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', 'sk-clear-me-0003')
            ->call('save');

        $this->assertSame('sk-clear-me-0003', config('ai.providers.dashscope.key'));

        Livewire::test(AssistantSettingsPage::class)
            ->call('clearKey')
            ->assertNotified(__('Saved API key cleared'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertNull($row->api_key);
        $this->assertSame('dashscope', $row->provider);
        $this->assertSame('qwen-max', $row->model);
        $this->assertSame('env-dashscope-key', config('ai.providers.dashscope.key'));
        $this->assertSame('dashscope', config('packstub-agents.provider'));
        $this->assertNull(DB::table('cmf_agent_assistant_settings')->value('api_key'));
    }

    public function test_clear_key_without_environment_key_removes_the_key_from_runtime_config(): void
    {
        $this->actingAs($this->actor('clear-null@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'zhipu')
            ->set('data.base_url', 'https://open.bigmodel.cn/api/paas/v4')
            ->set('data.model', 'glm-4.6')
            ->set('data.api_key', 'sk-zhipu-secret-0004')
            ->call('save');

        $this->assertSame('sk-zhipu-secret-0004', config('ai.providers.zhipu.key'));

        Livewire::test(AssistantSettingsPage::class)->call('clearKey');

        $this->assertNull(config('ai.providers.zhipu.key'));
        $this->assertNull(AssistantSetting::query()->firstOrFail()->api_key);
    }

    public function test_without_a_saved_row_runtime_config_stays_on_config_env(): void
    {
        $before = [
            config('ai.providers'),
            config('packstub-agents.provider'),
            config('packstub-agents.models'),
            config('packstub-agents.failover'),
        ];

        $settings = app(AssistantSettings::class);
        $settings->apply();

        $this->assertSame($before, [
            config('ai.providers'),
            config('packstub-agents.provider'),
            config('packstub-agents.models'),
            config('packstub-agents.failover'),
        ]);
        $this->assertNull($settings->record());

        // 表单只给出目录里的默认建议值，不写库。
        $values = $settings->values();
        $this->assertSame('deepseek', $values['provider']);
        $this->assertSame('https://api.deepseek.com/v1', $values['base_url']);
        $this->assertSame('deepseek-chat', $values['model']);
        $this->assertNull($values['api_key']);
    }

    public function test_missing_settings_table_is_tolerated(): void
    {
        Schema::dropIfExists('cmf_agent_assistant_settings');

        $before = config('packstub-agents.provider');
        $settings = app(AssistantSettings::class);

        $settings->apply();

        $this->assertNull($settings->record());
        $this->assertSame($before, config('packstub-agents.provider'));
        $this->assertSame('deepseek', $settings->values()['provider']);
        $this->assertFalse($settings->hasKey('deepseek'));
    }

    public function test_saved_settings_are_reapplied_before_each_queued_job(): void
    {
        $admin = $this->actor('queue@example.test', ['manage_assistant']);
        $this->actingAs($admin, 'web');

        app(AssistantSettings::class)->save([
            'provider' => 'dashscope',
            'base_url' => self::DASHSCOPE_URL,
            'model' => 'qwen-max',
            'api_key' => 'sk-queue-secret-0005',
        ], $admin);

        // 模拟保存前就已启动的队列 worker：运行时仍是 env 配置，且 provider 实例已缓存。
        config([
            'ai.providers.dashscope' => null,
            'packstub-agents.provider' => 'openai',
            'packstub-agents.failover' => [],
            'packstub-agents.models.dashscope' => null,
        ]);
        $manager = app(AiManager::class);
        $this->primeInstance($manager, 'dashscope');

        event(new JobProcessing('database', $this->fakeJob()));

        $this->assertSame('dashscope', config('packstub-agents.provider'));
        $this->assertSame('openai-compatible', config('ai.providers.dashscope.driver'));
        $this->assertSame(self::DASHSCOPE_URL, config('ai.providers.dashscope.url'));
        $this->assertSame('sk-queue-secret-0005', config('ai.providers.dashscope.key'));
        $this->assertSame('qwen-max', config('ai.providers.dashscope.models.text.default'));
        $this->assertSame('qwen-max', config('packstub-agents.models.dashscope.auto.model'));
        $this->assertArrayNotHasKey('dashscope', $this->managerInstances($manager));
    }

    // ---------------------------------------------------------------
    // 测试连接
    // ---------------------------------------------------------------

    public function test_connection_success_uses_form_values_without_saving_and_restores_runtime_config(): void
    {
        Http::fake([
            self::DASHSCOPE_URL.'/chat/completions' => Http::response([
                'id' => 'chatcmpl-1',
                'model' => 'qwen-max',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'OK'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 1, 'total_tokens' => 6],
            ], 200),
        ]);

        $this->actingAs($this->actor('test-ok@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', 'sk-connection-ok-0006')
            ->call('testConnection')
            ->assertNotified(__('Connection succeeded'));

        Http::assertSent(static fn (Request $request): bool => $request->url() === self::DASHSCOPE_URL.'/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer sk-connection-ok-0006')
            && ($request['model'] ?? null) === 'qwen-max');

        // 测试连接不落库，也不改变运行时配置。
        $this->assertNull(AssistantSetting::query()->first());
        $this->assertSame('openai', config('packstub-agents.provider'));
        $this->assertNull(config('ai.providers.dashscope'));
        $this->assertNull(config('packstub-agents.models.dashscope'));
        $this->assertSame('gpt-env', config('packstub-agents.models.openai.auto.model'));
    }

    public function test_connection_failure_uses_saved_key_and_reports_without_the_key(): void
    {
        $secret = 'sk-saved-secret-0007';
        Http::fake(['*' => Http::response(['error' => ['message' => 'Incorrect API key provided: '.$secret]], 401)]);

        $admin = $this->actor('test-fail@example.test', ['manage_assistant']);
        $this->actingAs($admin, 'web');

        app(AssistantSettings::class)->save([
            'provider' => 'dashscope',
            'base_url' => self::DASHSCOPE_URL,
            'model' => 'qwen-max',
            'api_key' => $secret,
        ], $admin);

        // 表单里不重新输入密钥，测试连接应使用已保存的密钥。
        Livewire::test(AssistantSettingsPage::class)
            ->assertSet('data.api_key', null)
            ->call('testConnection')
            ->assertNotified(__('Connection failed'));

        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer '.$secret));
    }

    public function test_connection_failure_messages_never_echo_key_or_upstream_body(): void
    {
        $secret = 'sk-super-secret-value-0008';

        Http::fake(['*' => Http::response(['error' => ['message' => 'Incorrect API key provided: '.$secret]], 401)]);
        $unauthorized = app(ConnectionTester::class)->test([
            'provider' => 'dashscope',
            'base_url' => self::DASHSCOPE_URL,
            'model' => 'qwen-max',
            'api_key' => $secret,
        ]);

        $this->assertFalse($unauthorized['ok']);
        $this->assertStringContainsString('401', $unauthorized['message']);
        $this->assertStringNotContainsString($secret, $unauthorized['message']);
        $this->assertStringNotContainsString('Incorrect API key', $unauthorized['message']);

        Http::fake(['*' => static function (): never {
            throw new ConnectionException('cURL error 28: timeout while sending sk-super-secret-value-0008');
        }]);
        $timeout = app(ConnectionTester::class)->test([
            'provider' => 'dashscope',
            'base_url' => self::DASHSCOPE_URL,
            'model' => 'qwen-max',
            'api_key' => $secret,
        ]);

        $this->assertFalse($timeout['ok']);
        $this->assertStringContainsString('无法连接', $timeout['message']);
        $this->assertStringNotContainsString($secret, $timeout['message']);
    }

    public function test_connection_rejects_missing_key_invalid_url_and_unknown_provider_without_http(): void
    {
        Http::fake();
        $tester = app(ConnectionTester::class);

        $noKey = $tester->test(['provider' => 'custom', 'base_url' => 'https://llm.example.test/v1', 'model' => 'm', 'api_key' => '']);
        $this->assertFalse($noKey['ok']);
        $this->assertStringContainsString('API Key', $noKey['message']);

        $plainHttp = $tester->test(['provider' => 'custom', 'base_url' => 'http://llm.example.test/v1', 'model' => 'm', 'api_key' => 'sk-x']);
        $this->assertFalse($plainHttp['ok']);
        $this->assertStringContainsString('https', $plainHttp['message']);

        $unknown = $tester->test(['provider' => 'no-such-provider', 'base_url' => 'https://llm.example.test/v1', 'model' => 'm', 'api_key' => 'sk-x']);
        $this->assertFalse($unknown['ok']);
        $this->assertSame('不支持的提供商。', $unknown['message']);

        $noModel = $tester->test(['provider' => 'custom', 'base_url' => 'https://llm.example.test/v1', 'model' => '', 'api_key' => 'sk-x']);
        $this->assertFalse($noModel['ok']);
        $this->assertStringContainsString('模型', $noModel['message']);

        Http::assertNothingSent();
    }

    public function test_queued_jobs_are_not_broken_by_a_saved_row_with_an_empty_base_url(): void
    {
        $this->actingAs($this->actor('queue-empty-url@example.test', ['manage_assistant']), 'web');

        // custom 目录项没有默认 Base URL：空 base_url 会让底层 apply() 的 BaseUrl::normalize() 抛异常。
        AssistantSetting::query()->create([
            'provider' => 'custom',
            'base_url' => '',
            'model' => 'custom-model',
            'api_key' => null,
        ]);

        $this->assertApplyWouldThrow();

        Log::spy();
        $reached = false;
        Event::listen(JobProcessing::class, static function () use (&$reached): void {
            $reached = true;
        });

        event(new JobProcessing('database', $this->fakeJob()));

        // 监听器自己兜住异常：事件继续派发，任务不受影响，运行时配置保持 config/env。
        $this->assertTrue($reached);
        $this->assertSame('openai', config('packstub-agents.provider'));
        $this->assertSame('env-openai-key', config('ai.providers.openai.key'));

        Log::shouldHaveReceived('warning')
            ->withArgs(static fn (...$args): bool => is_string($args[0] ?? null)
                && str_contains($args[0], '应用助手 LLM 设置失败')
                && ($args[1]['exception_type'] ?? null) === InvalidArgumentException::class)
            ->once();
    }

    public function test_queued_jobs_are_not_broken_by_a_saved_row_with_an_illegal_base_url(): void
    {
        $this->actingAs($this->actor('queue-bad-url@example.test', ['manage_assistant']), 'web');

        AssistantSetting::query()->create([
            'provider' => 'dashscope',
            'base_url' => 'http://not-https.example.test/v1',
            'model' => 'qwen-max',
            'api_key' => null,
        ]);

        $this->assertApplyWouldThrow();

        Log::spy();
        $reached = false;
        Event::listen(JobProcessing::class, static function () use (&$reached): void {
            $reached = true;
        });

        event(new JobProcessing('database', $this->fakeJob()));

        $this->assertTrue($reached);
        $this->assertSame('openai', config('packstub-agents.provider'));
        $this->assertSame('env-openai-key', config('ai.providers.openai.key'));
        $this->assertArrayNotHasKey('dashscope', (array) config('ai.providers'));

        Log::shouldHaveReceived('warning')
            ->withArgs(static fn (...$args): bool => is_string($args[0] ?? null)
                && str_contains($args[0], '应用助手 LLM 设置失败')
                && ($args[1]['exception_type'] ?? null) === InvalidArgumentException::class)
            ->once();
    }

    public function test_a_real_sync_queued_job_still_runs_when_the_saved_row_is_illegal(): void
    {
        $this->actingAs($this->actor('queue-sync@example.test', ['manage_assistant']), 'web');

        AssistantSetting::query()->create([
            'provider' => 'custom',
            'base_url' => 'http://not-https.example.test/v1',
            'model' => 'custom-model',
            'api_key' => null,
        ]);

        Log::spy();

        dispatch(new AssistantSettingsProbeJob);

        $this->assertSame(1, AssistantSettingsProbeJob::$handled);
        $this->assertSame('openai', config('packstub-agents.provider'));

        Log::shouldHaveReceived('warning')
            ->withArgs(static fn (...$args): bool => is_string($args[0] ?? null)
                && str_contains($args[0], '应用助手 LLM 设置失败'))
            ->atLeast()->once();
    }

    // ---------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------

    /**
     * 证明底层 AssistantSettings::apply() 遇到非法 base_url 确实会抛异常——所以队列监听器必须自己兜住。
     */
    private function assertApplyWouldThrow(): void
    {
        $thrown = false;

        try {
            app(AssistantSettings::class)->apply();
        } catch (InvalidArgumentException) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'AssistantSettings::apply() 应当因非法 Base URL 抛出 InvalidArgumentException。');
    }

    private function navigationGroup(string $label): ?NavigationGroup
    {
        foreach (Filament::getNavigation() as $group) {
            if ($group instanceof NavigationGroup && (string) $group->getLabel() === $label) {
                return $group;
            }
        }

        return null;
    }


    private function fakeJob(): \Illuminate\Contracts\Queue\Job
    {
        return new class implements \Illuminate\Contracts\Queue\Job
        {
            public function uuid() { return 'test-uuid'; }
            public function getJobId() { return '1'; }
            public function payload() { return []; }
            public function fire() {}
            public function release($delay = 0) {}
            public function isReleased() { return false; }
            public function delete() {}
            public function isDeleted() { return false; }
            public function isDeletedOrReleased() { return false; }
            public function attempts() { return 1; }
            public function hasFailed() { return false; }
            public function markAsFailed() {}
            public function fail($e = null) {}
            public function maxTries() { return null; }
            public function maxExceptions() { return null; }
            public function timeout() { return null; }
            public function retryUntil() { return null; }
            public function getName() { return 'TestJob'; }
            public function resolveName() { return 'TestJob'; }
            public function resolveQueuedJobClass() { return 'TestJob'; }
            public function getConnectionName() { return 'database'; }
            public function getQueue() { return 'default'; }
            public function getRawBody() { return ''; }
        };
    }

    private function actor(string $email, array $abilities = []): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Assistant actor',
            'email' => $email,
            'password' => 'test-only',
            'abilities' => $abilities,
        ]);
    }

    /** @return array<string, mixed> */
    private function managerInstances(AiManager $manager): array
    {
        return (array) (new ReflectionProperty($manager, 'instances'))->getValue($manager);
    }

    private function primeInstance(AiManager $manager, string $name): void
    {
        $property = new ReflectionProperty($manager, 'instances');
        $instances = (array) $property->getValue($manager);
        $instances[$name] = new stdClass;
        $property->setValue($manager, $instances);
    }
}

/**
 * 真实走一遍 sync 队列的最小任务，用来证明 JobProcessing 监听器抛错不会影响任务执行。
 */
final class AssistantSettingsProbeJob implements ShouldQueue
{
    public static int $handled = 0;

    public function handle(): void
    {
        self::$handled++;
    }
}
