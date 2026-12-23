<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant\AssistantSetting;
use Quansitech\Cmf\Agent\Assistant\ModelListFetcher;
use Quansitech\Cmf\Agent\Pages\AssistantSettingsPage;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 模型列表实时拉取（GET {base_url}/models）：页面「获取模型」、切换提供商/改 Base URL
 * 自动拉取、失败降级手动输入、权限保护、Base URL 校验、缓存与脱敏。
 */
final class AssistantModelListTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('ai.default', 'openai');
        $app['config']->set('ai.providers', [
            'openai' => ['driver' => 'openai', 'key' => 'env-openai-key', 'url' => 'https://api.openai.com/v1'],
        ]);
        $app['config']->set('packstub-agents.provider', 'openai');
        $app['config']->set('packstub-agents.models', [
            'openai' => ['auto' => ['label' => null, 'model' => 'gpt-env', 'effort' => null]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_ASSISTANT, static fn (TestUser $user): bool => in_array('manage_assistant', $user->abilities, true));
    }

    // ---------------------------------------------------------------
    // 页面：获取模型
    // ---------------------------------------------------------------

    public function test_fetch_models_fills_the_model_datalist_without_saving(): void
    {
        Http::fake([
            'https://api.moonshot.cn/v1/models' => Http::response([
                'object' => 'list',
                'data' => [['id' => 'moonshot-v1-8k', 'object' => 'model'], ['id' => 'kimi-k2', 'object' => 'model']],
            ], 200),
        ]);

        $this->actingAs($this->actor('models-ok@example.test', ['manage_assistant']), 'web');

        $component = Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'kimi')
            ->set('data.api_key', 'sk-models-ok-0001')
            ->call('fetchModels')
            ->assertNotified(__('Models fetched'))
            ->assertSee('kimi-k2', false)
            ->assertSee('moonshot-v1-8k', false);

        $component->assertSet('modelOptions', ['kimi-k2', 'moonshot-v1-8k']);

        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://api.moonshot.cn/v1/models'
            && $request->hasHeader('Authorization', 'Bearer sk-models-ok-0001')
            && $request->method() === 'GET');

        $this->assertNull(AssistantSetting::query()->first());
    }

    public function test_model_field_still_accepts_manual_input_after_fetching(): void
    {
        Http::fake([
            'https://api.moonshot.cn/v1/models' => Http::response(['data' => [['id' => 'kimi-k2']]], 200),
        ]);

        $this->actingAs($this->actor('models-manual@example.test', ['manage_assistant']), 'web');

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'kimi')
            ->set('data.api_key', 'sk-models-manual-0002')
            ->call('fetchModels')
            ->assertNotified(__('Models fetched'))
            ->set('data.model', 'my-custom-model')
            ->call('save')
            ->assertNotified(__('Assistant settings saved'));

        $this->assertSame('my-custom-model', AssistantSetting::query()->firstOrFail()->model);
        $this->assertSame('my-custom-model', config('ai.providers.kimi.models.text.default'));
    }

    public function test_switching_provider_fetches_models_with_typed_key(): void
    {
        Http::fake([
            'https://dashscope.aliyuncs.com/compatible-mode/v1/models' => Http::response([
                'data' => [['id' => 'qwen-plus'], ['id' => 'qwen-max']],
            ], 200),
        ]);

        $this->actingAs($this->actor('models-switch@example.test', ['manage_assistant']), 'web');

        $component = Livewire::test(AssistantSettingsPage::class)
            ->set('data.api_key', 'sk-models-switch-0003')
            ->set('data.provider', 'dashscope');

        $component->assertSet('modelOptions', ['qwen-max', 'qwen-plus']);
        Http::assertSent(static fn (Request $request): bool => $request->url() === 'https://dashscope.aliyuncs.com/compatible-mode/v1/models');
    }

    public function test_changing_base_url_fetches_models_for_the_new_endpoint(): void
    {
        Http::fake([
            'https://proxy.example.test/v1/models' => Http::response(['data' => [['id' => 'proxy-model']]], 200),
        ]);

        $this->actingAs($this->actor('models-url@example.test', ['manage_assistant']), 'web');

        $component = Livewire::test(AssistantSettingsPage::class)
            ->set('data.api_key', 'sk-models-url-0004')
            ->set('data.provider', 'custom')
            ->set('data.base_url', 'https://proxy.example.test/v1');

        $component->assertSet('modelOptions', ['proxy-model']);
    }

    public function test_fetch_failure_keeps_manual_input_available_and_hides_the_key(): void
    {
        $secret = 'sk-bad-models-0005';
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid key '.$secret]], 401)]);

        $this->actingAs($this->actor('models-fail@example.test', ['manage_assistant']), 'web');

        $component = Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'kimi')
            ->set('data.api_key', $secret)
            ->call('fetchModels')
            ->assertNotified(__('Could not fetch models'));

        $component->assertSet('modelOptions', []);

        // 降级：模型输入框仍可手动填写并保存。
        $component->set('data.model', 'manual-after-failure')->call('save')->assertNotified(__('Assistant settings saved'));
        $this->assertSame('manual-after-failure', AssistantSetting::query()->firstOrFail()->model);
    }

    public function test_fetch_models_is_forbidden_without_the_assistant_ability(): void
    {
        $this->actingAs($this->actor('models-denied@example.test'), 'web');
        Http::fake();

        Livewire::test(AssistantSettingsPage::class)->assertForbidden();

        try {
            (new AssistantSettingsPage)->fetchModels();
            $this->fail('Expected 403 from fetchModels().');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------
    // ModelListFetcher
    // ---------------------------------------------------------------

    public function test_fetcher_accepts_object_and_string_model_lists(): void
    {
        Http::fake([
            'https://a.example.test/v1/models' => Http::response(['data' => [['id' => 'b-model'], ['id' => 'a-model'], ['id' => 'a-model']]], 200),
            'https://b.example.test/v1/models' => Http::response(['data' => ['z-model', 'y-model']], 200),
        ]);

        $fetcher = app(ModelListFetcher::class);

        $objects = $fetcher->fetch('custom', 'https://a.example.test/v1', 'sk-x');
        $this->assertTrue($objects['ok']);
        $this->assertSame(['a-model', 'b-model'], $objects['models']);

        $strings = $fetcher->fetch('custom', 'https://b.example.test/v1', 'sk-x');
        $this->assertTrue($strings['ok']);
        $this->assertSame(['y-model', 'z-model'], $strings['models']);
    }

    public function test_fetcher_rejects_unsafe_or_invalid_base_urls_without_sending_requests(): void
    {
        Http::fake();
        $fetcher = app(ModelListFetcher::class);

        foreach ([
            ['http://api.example.test/v1', 'https'],
            ['https://user:pass@api.example.test/v1', '用户名或密码'],
            ['https://api.example.test/v1?x=1', '查询参数'],
            ['ftp://api.example.test/v1', 'http'],
            ['not-a-url', 'http'],
            ['', 'Base URL'],
        ] as [$url, $needle]) {
            $result = $fetcher->fetch('custom', $url, 'sk-x');

            $this->assertFalse($result['ok'], 'URL should be rejected: '.$url);
            $this->assertStringContainsString($needle, $result['message'], 'URL: '.$url);
        }

        Http::assertNothingSent();
    }

    public function test_fetcher_allows_loopback_http_without_authorization_header(): void
    {
        Http::fake([
            'http://127.0.0.1:11434/v1/models' => Http::response(['data' => [['id' => 'llama3']]], 200),
        ]);

        $result = app(ModelListFetcher::class)->fetch('custom', 'http://127.0.0.1:11434/v1', '');

        $this->assertTrue($result['ok']);
        $this->assertSame(['llama3'], $result['models']);
        Http::assertSent(static fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    public function test_fetcher_maps_failures_to_sanitized_chinese_messages(): void
    {
        $secret = 'sk-never-echo-0006';
        $fetcher = app(ModelListFetcher::class);

        Http::fake([
            'https://a.example.test/*' => Http::response(['error' => 'bad '.$secret], 401),
            'https://b.example.test/*' => Http::response('', 404),
            'https://c.example.test/*' => Http::response('', 302, ['Location' => 'https://evil.example.test/v1/models']),
            'https://d.example.test/*' => Http::response('<html>not json '.$secret.'</html>', 200),
            'https://e.example.test/*' => Http::response(['data' => []], 200),
            'https://f.example.test/*' => static function () use ($secret): never {
                throw new ConnectionException('cURL error 28: '.$secret);
            },
        ]);

        $unauthorized = $fetcher->fetch('custom', 'https://a.example.test/v1', $secret);
        $this->assertFalse($unauthorized['ok']);
        $this->assertStringContainsString('401', $unauthorized['message']);
        $this->assertStringNotContainsString($secret, $unauthorized['message']);

        $missing = $fetcher->fetch('custom', 'https://b.example.test/v1', $secret);
        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('404', $missing['message']);

        $redirect = $fetcher->fetch('custom', 'https://c.example.test/v1', $secret);
        $this->assertFalse($redirect['ok']);
        $this->assertStringContainsString('重定向', $redirect['message']);

        $html = $fetcher->fetch('custom', 'https://d.example.test/v1', $secret);
        $this->assertFalse($html['ok']);
        $this->assertStringContainsString('模型', $html['message']);
        $this->assertStringNotContainsString($secret, $html['message']);

        $empty = $fetcher->fetch('custom', 'https://e.example.test/v1', $secret);
        $this->assertFalse($empty['ok']);

        $timeout = $fetcher->fetch('custom', 'https://f.example.test/v1', $secret);
        $this->assertFalse($timeout['ok']);
        $this->assertStringContainsString('无法连接', $timeout['message']);
        $this->assertStringNotContainsString($secret, $timeout['message']);
    }

    public function test_fetcher_aborts_oversized_responses(): void
    {
        config(['cmf-agent.assistant.models_max_bytes' => 1024]);

        $body = json_encode(['data' => array_fill(0, 200, ['id' => str_repeat('m', 40)])]);
        $this->assertGreaterThan(1024, strlen((string) $body));

        Http::fake(['*' => Http::response($body, 200)]);

        $result = app(ModelListFetcher::class)->fetch('custom', 'https://big.example.test/v1', 'sk-x');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('过大', $result['message']);
    }

    public function test_model_list_is_cached_by_a_hashed_key_and_force_refresh_bypasses_it(): void
    {
        Http::fake([
            'https://api.moonshot.cn/v1/models' => Http::sequence()
                ->push(['data' => [['id' => 'm1']]])
                ->push(['data' => [['id' => 'm2']]])
                ->push(['data' => [['id' => 'm3']]]),
        ]);

        $fetcher = app(ModelListFetcher::class);

        $first = $fetcher->fetch('kimi', 'https://api.moonshot.cn/v1', 'sk-cache-0007');
        $cached = $fetcher->fetch('kimi', 'https://api.moonshot.cn/v1', 'sk-cache-0007');
        Http::assertSentCount(1);

        $this->assertSame(['m1'], $first['models']);
        $this->assertSame(['m1'], $cached['models']);
        $this->assertSame(['m1'], $fetcher->cached('kimi', 'https://api.moonshot.cn/v1', 'sk-cache-0007'));

        // 不同密钥（不同缓存键）会重新请求。
        $otherKey = $fetcher->fetch('kimi', 'https://api.moonshot.cn/v1', 'sk-cache-0008');
        Http::assertSentCount(2);
        $this->assertSame(['m2'], $otherKey['models']);

        // force 刷新绕过缓存。
        $forced = $fetcher->fetch('kimi', 'https://api.moonshot.cn/v1', 'sk-cache-0008', force: true);
        Http::assertSentCount(3);
        $this->assertSame(['m3'], $forced['models']);

        $cacheKey = ModelListFetcher::cacheKey('kimi', 'https://api.moonshot.cn/v1', 'sk-cache-0007');
        $this->assertStringNotContainsString('sk-cache-0007', $cacheKey);
        $this->assertStringNotContainsString('moonshot', $cacheKey);
        $this->assertSame(64 + strlen('cmf-agent:assistant:models:'), strlen($cacheKey));
    }

    // ---------------------------------------------------------------

    private function actor(string $email, array $abilities = []): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Models actor',
            'email' => $email,
            'password' => 'test-only',
            'abilities' => $abilities,
        ]);
    }
}
