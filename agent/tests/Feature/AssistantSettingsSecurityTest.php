<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\Livewire;
use Quansitech\Cmf\Agent\AgentPlugin;
use Quansitech\Cmf\Agent\Assistant\AssistantSetting;
use Quansitech\Cmf\Agent\CmfAgentTool;
use Quansitech\Cmf\Agent\Pages\AssistantSettingsPage;
use Quansitech\Cmf\Agent\ResourceTools\ResourceToolRegistry;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;
use ReflectionClass;

/**
 * 安全边界：设置表不进助手工具 / MCP / Resource 白名单；密钥不进日志与通知。
 */
final class AssistantSettingsSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), SanctumServiceProvider::class];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((new ReflectionClass(SanctumServiceProvider::class))->getFileName(), 2).'/database/migrations');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.url', 'https://filament.example.test');
        $app['config']->set('cmf-agent.public_url', null);
        $app['config']->set('cmf-agent.enable_packstub_mcp', true);
        $app['config']->set('cmf-agent.oauth.enabled', true);
        $app['config']->set('cmf-agent.agent_access', true);
        $app['config']->set('packstub-agents.mcp.enabled', true);
        $app['config']->set('packstub-agents.mcp.path', 'mcp');
        $app['config']->set('packstub-agents.tool_log.enabled', false);
        $app['config']->set('ai.providers', [
            'openai' => ['driver' => 'openai', 'key' => 'env-openai-key', 'url' => 'https://api.openai.com/v1'],
        ]);
        $app['config']->set('packstub-agents.provider', 'openai');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define(AgentPlugin::MANAGE_ASSISTANT, static fn (TestUser $user): bool => in_array('manage_assistant', $user->abilities, true));
        Gate::define(AgentPlugin::MANAGE_TOKENS, static fn (TestUser $user): bool => in_array('manage_agent_tokens', $user->abilities, true));
    }

    public function test_settings_model_and_page_are_not_tool_sources(): void
    {
        $this->assertFalse(is_subclass_of(AssistantSetting::class, Resource::class));
        $this->assertFalse(is_subclass_of(AssistantSettingsPage::class, CmfAgentTool::class));

        // 即使宿主把设置表模型写进 tools 配置，也因不是 CmfAgentTool 而被拒绝。
        config(['cmf-agent.tools' => [AssistantSetting::class]]);

        try {
            AgentPlugin::toolClasses(Filament::getPanel('admin'));
            $this->fail('Expected InvalidArgumentException for a non-tool class.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('CmfAgentTool', $exception->getMessage());
        }
    }

    public function test_settings_table_is_rejected_even_if_whitelisted_as_a_resource(): void
    {
        config(['cmf-agent.tools' => []]);
        config([
            'cmf-agent.resource_tools' => [
                'enabled' => true,
                'resources' => [
                    AssistantSetting::class => ['tools' => ['list', 'get', 'create', 'update']],
                ],
                'exclude' => [],
                'per_page_max' => 50,
                'columns_bypass' => [],
                'persist_resources' => true,
                'write_tools' => ['enabled' => true],
            ],
        ]);

        ResourceToolRegistry::forgetNameBindings();
        ResourceToolRegistry::flush();

        $classes = ResourceToolRegistry::make(Filament::getPanel('admin'))->toolClasses(true);

        $this->assertSame([], $classes);
        $this->assertSame([], AgentPlugin::toolClasses(Filament::getPanel('admin')));
    }

    public function test_mcp_tools_do_not_list_or_accept_the_settings_table(): void
    {
        $user = $this->actor('mcp@example.test', ['read', 'manage_agent_tokens']);
        $token = $user->createToken('Read', ['read'])->plainTextToken;

        $names = $this->mcpToolNames($this->listMcpTools($token)->assertOk());

        foreach ($names as $name) {
            $lower = strtolower($name);
            $this->assertStringNotContainsString('assistant', $lower);
            $this->assertStringNotContainsString('setting', $lower);
            $this->assertStringNotContainsString('cmf_agent_assistant', $lower);
        }

        $registered = $this->listRegisteredTools($token)->assertOk();

        foreach ((array) $registered->json('result.tools', []) as $tool) {
            $lower = strtolower((string) ($tool['name'] ?? ''));
            $this->assertStringNotContainsString('assistant', $lower);
            $this->assertStringNotContainsString('setting', $lower);
            $this->assertStringNotContainsString('cmf_agent_assistant', $lower);
        }

        // 猜表名或猜工具名调用，一律按未知工具拒绝。
        foreach (['cmf_agent_assistant_settings', 'assistant_settings', 'assistant_settings_list', 'assistant_settings_get', 'assistant-settings'] as $guessed) {
            $response = $this->callMcpTool($token, $guessed, []);
            $this->assertTrue((bool) $response->json('result.isError'), 'Guessed tool must be rejected: '.$guessed);
        }
    }

    public function test_secret_never_reaches_logs_or_saved_rows_in_plaintext(): void
    {
        $secret = 'sk-logcheck-9f8e7d6c5b4a';
        $admin = $this->actor('logs@example.test', ['manage_assistant']);
        $this->actingAs($admin, 'web');

        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid key '.$secret]], 401)]);

        Livewire::test(AssistantSettingsPage::class)
            ->set('data.provider', 'dashscope')
            ->set('data.base_url', 'https://dashscope.aliyuncs.com/compatible-mode/v1')
            ->set('data.model', 'qwen-max')
            ->set('data.api_key', $secret)
            ->call('save')
            ->assertDontSee($secret)
            ->call('testConnection')
            ->assertNotified(__('Connection failed'))
            ->call('fetchModels')
            ->assertNotified(__('Could not fetch models'));

        $row = AssistantSetting::query()->firstOrFail();
        $this->assertSame($secret, $row->api_key);
        $this->assertStringNotContainsString($secret, json_encode($row->toArray()));

        $raw = json_encode(\Illuminate\Support\Facades\DB::table('cmf_agent_assistant_settings')->get());
        $this->assertStringNotContainsString($secret, (string) $raw);

        foreach ($logged as $line) {
            $this->assertStringNotContainsString($secret, $line);
        }

        Livewire::test(AssistantSettingsPage::class)
            ->call('clearKey')
            ->assertNotified(__('Saved API key cleared'));

        $this->assertNull(AssistantSetting::query()->firstOrFail()->api_key);

        foreach ($logged as $line) {
            $this->assertStringNotContainsString($secret, $line);
        }
    }

    // ---------------------------------------------------------------

    private function actor(string $email, array $abilities = []): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Security actor',
            'email' => $email,
            'password' => 'test-only',
            'abilities' => $abilities,
        ]);
    }
}
