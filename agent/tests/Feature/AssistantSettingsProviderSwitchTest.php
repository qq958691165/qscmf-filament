<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant\AssistantSetting;
use Quansitech\Cmf\Agent\Assistant\AssistantSettings;
use Quansitech\Cmf\Agent\Assistant\ConnectionTester;
use Quansitech\Cmf\Agent\Pages\AssistantSettingsPage;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;

/**
 * 回归（验收 B8）：切换提供商且 API Key 留空保存时，旧提供商保存的密钥必须被清除，
 * 不得被绑定到新提供商、也不得作为 Bearer 发往新 Base URL。
 *
 * 密钥归属规则：单行设置表只存一把密钥，且它只属于保存它时的那个提供商。
 *  - 同 provider 留空：保留已保存密钥（见 AssistantSettingsPageTest::test_saving_with_blank_key_keeps_the_existing_secret）；
 *  - 切换 provider 且填了新密钥：新密钥覆盖；
 *  - 切换 provider 且留空：已保存密钥置 null，新 provider 回退到它自己的 config/env；
 *  - 因此切走再切回原 provider 时旧密钥不会「复活」（预期行为）。
 */
final class AssistantSettingsProviderSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const string DEEPSEEK_URL = 'https://api.deepseek.com/v1';

    private const string DASHSCOPE_URL = 'https://dashscope.aliyuncs.com/compatible-mode/v1';

    private const string CUSTOM_URL = 'https://llm.example.test/v1';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('ai.default', 'openai');
        $app['config']->set('ai.providers', [
            'openai' => [
                'driver' => 'openai',
                'key' => 'env-openai-key',
                'url' => 'https://api.openai.com/v1',
            ],
        ]);
        $app['config']->set('packstub-agents.provider', 'openai');
        $app['config']->set('packstub-agents.failover', []);
        $app['config']->set('packstub-agents.models.openai.auto.model', 'gpt-env');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_ASSISTANT, static fn (TestUser $user): bool => in_array('manage_assistant', $user->abilities, true));
    }

    public function test_switching_provider_with_blank_key_drops_the_previous_provider_secret(): void
    {
        $secret = 'sk-r7-pts-iobfqw-0715';
        $this->actingAs($this->actor('switch-drop@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $this->assertSame($secret, config('ai.providers.deepseek.key'));

        // 切到没有 env 密钥的 custom，API Key 留空保存。
        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'custom')
            ->set('data.base_url', self::CUSTOM_URL)
            ->set('data.model', 'custom-model')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame('custom', $row->provider);
        $this->assertNull($row->api_key);
        $this->assertNull(DB::table('cmf_agent_assistant_settings')->value('api_key'));

        $settings = app(AssistantSettings::class);
        $this->assertNull($settings->storedKey());
        $this->assertNull($settings->keyFor('custom', null));
        $this->assertNull($settings->keyFor('deepseek', null));
        $this->assertFalse($settings->hasKey('custom'));
        $this->assertNull(config('ai.providers.custom.key'));
        $this->assertNotSame($secret, config('ai.providers.deepseek.key'));
        $this->assertSame('custom', config('packstub-agents.provider'));
    }

    public function test_switching_provider_with_blank_key_keeps_the_target_environment_key(): void
    {
        $secret = 'sk-b8-old-vendor-0002';
        config(['ai.providers.dashscope.key' => 'env-dashscope-key']);
        // 每次请求都返回新的响应对象：同一个 Http::response 实例的流体会被第一次读取消耗掉。
        Http::fake([
            self::DASHSCOPE_URL.'/models' => fn () => Http::response(['object' => 'list', 'data' => [['id' => 'qwen-max']]], 200),
            self::DASHSCOPE_URL.'/chat/completions' => fn () => Http::response($this->chatCompletion('OK'), 200),
            '*' => static fn () => Http::response([], 404),
        ]);

        $this->actingAs($this->actor('switch-env@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame('dashscope', $row->provider);
        $this->assertNull($row->api_key);
        $this->assertNull(DB::table('cmf_agent_assistant_settings')->value('api_key'));

        $settings = app(AssistantSettings::class);
        $this->assertSame('env-dashscope-key', config('ai.providers.dashscope.key'));
        $this->assertSame('env-dashscope-key', $settings->keyFor('dashscope', null));
        $this->assertTrue($settings->hasKey('dashscope'));
        $this->assertNotSame($secret, config('ai.providers.dashscope.key'));
        $this->assertNull(config('ai.providers.deepseek.key'));

        // 获取模型 / 测试连接只带目标自己的 env 密钥，绝不能带旧厂商密钥。
        Livewire::test(AssistantSettingsPage::class)->call('fetchModels')->assertNotified(__('Models fetched'));
        Livewire::test(AssistantSettingsPage::class)->call('testConnection')->assertNotified(__('Connection succeeded'));

        Http::assertSent(static fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer env-dashscope-key'));
        Http::assertNotSent(static fn (Request $request): bool => str_contains((string) ($request->header('Authorization')[0] ?? ''), $secret));
    }

    public function test_switching_provider_with_blank_key_sends_no_request_for_models_or_connection(): void
    {
        $secret = 'sk-b8-old-vendor-0003';
        Http::fake(['*' => static fn () => Http::response(['data' => [['id' => 'fake-model']]], 200)]);
        $this->actingAs($this->actor('switch-silent@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'custom')
            ->set('data.base_url', self::CUSTOM_URL)
            ->set('data.model', 'custom-model')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $this->assertFalse(app(AssistantSettings::class)->hasKey('custom'));

        Livewire::test(AssistantSettingsPage::class)
            ->call('fetchModels')
            ->assertNotified(__('Could not fetch models'));
        Livewire::test(AssistantSettingsPage::class)
            ->call('testConnection')
            ->assertNotified(__('Connection failed'));

        $direct = app(ConnectionTester::class)->test([
            'provider' => 'custom',
            'base_url' => self::CUSTOM_URL,
            'model' => 'custom-model',
            'api_key' => null,
        ]);
        $this->assertFalse($direct['ok']);
        $this->assertStringContainsString('API Key', $direct['message']);
        $this->assertStringNotContainsString($secret, $direct['message']);

        // 新提供商没有可用密钥：不得发出任何带旧密钥（或任何）Authorization 的请求。
        Http::assertNothingSent();
    }

    public function test_switching_provider_with_a_new_key_replaces_the_saved_secret(): void
    {
        $secret = 'sk-b8-old-vendor-0004';
        $replacement = 'sk-b8-new-vendor-0004';
        $this->actingAs($this->actor('switch-replace@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'custom')
            ->set('data.base_url', self::CUSTOM_URL)
            ->set('data.model', 'custom-model')
            ->set('data.api_key', $replacement)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame('custom', $row->provider);
        $this->assertSame($replacement, $row->api_key);
        $this->assertNotSame($replacement, DB::table('cmf_agent_assistant_settings')->value('api_key'));

        $settings = app(AssistantSettings::class);
        $this->assertSame($replacement, config('ai.providers.custom.key'));
        $this->assertSame($replacement, $settings->keyFor('custom', null));
        $this->assertNotSame($secret, config('ai.providers.custom.key'));
        $this->assertNotSame($secret, config('ai.providers.deepseek.key'));
        $this->assertNull($settings->keyFor('deepseek', null));
    }

    public function test_switching_away_and_back_does_not_resurrect_the_previous_secret(): void
    {
        $secret = 'sk-b8-old-vendor-0005';
        config(['ai.providers.deepseek.key' => 'env-deepseek-key']);
        Http::fake(['*' => static fn () => Http::response(['data' => [['id' => 'fake-model']]], 200)]);
        $this->actingAs($this->actor('switch-back@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $this->assertSame($secret, config('ai.providers.deepseek.key'));

        // 切走：旧 provider 的运行时密钥还原为它自己的 env 值，保存的密钥被清除。
        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $this->assertNull(DB::table('cmf_agent_assistant_settings')->value('api_key'));
        $this->assertSame('env-deepseek-key', config('ai.providers.deepseek.key'));

        // 切回 deepseek 且仍留空：只能用 deepseek 自己的 env 密钥，旧密钥不复活。
        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame('deepseek', $row->provider);
        $this->assertNull($row->api_key);
        $this->assertNull(DB::table('cmf_agent_assistant_settings')->value('api_key'));

        $settings = app(AssistantSettings::class);
        $this->assertSame('env-deepseek-key', config('ai.providers.deepseek.key'));
        $this->assertSame('env-deepseek-key', $settings->keyFor('deepseek', null));
        $this->assertNotSame($secret, config('ai.providers.deepseek.key'));
        $this->assertNotSame($secret, $settings->keyFor('deepseek', null));
        Http::assertNotSent(static fn (Request $request): bool => str_contains((string) ($request->header('Authorization')[0] ?? ''), $secret));
    }

    public function test_page_key_hint_matches_the_available_key_after_switching_with_blank_key(): void
    {
        $secret = 'sk-p3-ghb-zbazhi-3126';
        Http::fake(['*' => static fn () => Http::response(['data' => [['id' => 'fake-model']]], 200)]);
        $this->actingAs($this->actor('switch-hint@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'deepseek')
            ->set('data.base_url', self::DEEPSEEK_URL)
            ->set('data.model', 'deepseek-chat')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        // 目标没有可用密钥：页面必须显示「尚未配置密钥」，不能显示「已配置」。
        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'custom')
            ->set('data.base_url', self::CUSTOM_URL)
            ->set('data.model', 'custom-model')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'))
            ->assertSet('data.api_key', null)
            ->assertSee(__('No key configured yet.'))
            ->assertDontSee(__('A key is configured. Leave blank to keep it.'));

        $settings = app(AssistantSettings::class);
        $this->assertNull($settings->keyFor('custom', null));
        $this->assertFalse($settings->hasKey('custom'));

        // 目标有 env 密钥：页面显示「已配置」，且确实有可用密钥。
        config(['ai.providers.dashscope.key' => 'env-dashscope-key']);

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', self::DASHSCOPE_URL)
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', '')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'))
            ->assertSet('data.api_key', null)
            ->assertSee(__('A key is configured. Leave blank to keep it.'))
            ->assertDontSee(__('No key configured yet.'));

        $this->assertSame('env-dashscope-key', $settings->keyFor('dashscope', null));
        $this->assertTrue($settings->hasKey('dashscope'));
    }

    /** @return array<string, mixed> */
    private function chatCompletion(string $text): array
    {
        return [
            'id' => 'chatcmpl-test',
            'model' => 'test-model',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $text],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 1, 'total_tokens' => 6],
        ];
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
}
