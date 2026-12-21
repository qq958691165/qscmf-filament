<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Laravel\Ai\AiServiceProvider;
use Laravel\Mcp\Server\McpServiceProvider;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Packstub\Agents\AgentsServiceProvider;
use Packstub\FilamentAgents\FilamentAgentsServiceProvider;
use Quansitech\Cmf\Agent\CmfAgentServiceProvider;
use Quansitech\Cmf\Agent\Support\DiscoveredAgentTools;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\Fixtures\Providers\AdminPanelProvider;
use Quansitech\Cmf\Core\CmfCoreServiceProvider;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            SchemasServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            TablesServiceProvider::class,
            NotificationsServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,
            LivewireServiceProvider::class,
            McpServiceProvider::class,
            AiServiceProvider::class,
            AgentsServiceProvider::class,
            FilamentAgentsServiceProvider::class,
            CmfCoreServiceProvider::class,
            AdminPanelProvider::class,
            CmfAgentServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('app.locale', 'zh_CN');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('auth.providers.users.model', TestUser::class);

        $app['config']->set('cmf-agent.panel', 'admin');
        $app['config']->set('cmf-agent.name', 'CMF 助手');
        $app['config']->set('cmf-agent.driver', 'sync');
        $app['config']->set('cmf-agent.tools', []);

        $app['config']->set('packstub-agents.tool_log.enabled', false);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }

    protected function setUp(): void
    {
        // 必须在 parent::setUp() 启动面板之前清空，避免上个用例的自动发现缓存影响面板构建。
        DiscoveredAgentTools::flush();

        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /** @return array<string, string> */
    protected function consentForm(TestResponse $response): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML((string) $response->getContent());
        $fields = [];

        foreach ((new \DOMXPath($document))->query('//form/input[@type="hidden"]') as $input) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return ['decision' => 'approve', ...$fields];
    }

    /**
     * The business tools the current user may call right now, as cmf_list_tools
     * reports them (names and short summaries only; no full schema).
     *
     * @return list<string>
     */
    protected function mcpToolNames(TestResponse $response): array
    {
        $payload = json_decode((string) $response->getContent(), true);
        $text = $payload['result']['content'][0]['text'] ?? null;
        $decoded = is_string($text) ? json_decode($text, true) : null;

        return array_values(array_map(
            static fn (array $tool): string => (string) ($tool['name'] ?? ''),
            (array) ($decoded['tools'] ?? []),
        ));
    }

    /**
     * The structured result cmf_call_tool / cmf_get_tool_schema / cmf_authenticate
     * returned, decoded from the JSON-RPC text content.
     *
     * @return array<string, mixed>
     */
    protected function mcpPayload(TestResponse $response): array
    {
        $payload = json_decode((string) $response->getContent(), true);
        $text = $payload['result']['content'][0]['text'] ?? null;
        $decoded = is_string($text) ? json_decode($text, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The MCP endpoint these helpers talk to. A test that registers its own
     * server class moves it, so the four CMF entry points stay out of the way.
     */
    protected string $mcpPath = '/mcp';

    /** POST one JSON-RPC call to the MCP endpoint, optionally with a bearer token. */
    protected function mcpRpc(?string $token, string $method, array $params = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson($this->mcpPath, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], array_filter([
            'Authorization' => $token === null ? null : 'Bearer '.$token,
            'Accept' => 'application/json, text/event-stream',
        ]));
    }

    /**
     * List the business tools the token's user may call right now, through
     * cmf_list_tools. The answer is reshaped into a tools/list result so tests
     * keep asserting what the business tools are, not the wrapper.
     */
    protected function listMcpTools(string $token): TestResponse
    {
        $response = $this->mcpRpc($token, 'tools/call', ['name' => 'cmf_list_tools', 'arguments' => []]);
        $payload = $this->mcpPayload($response);

        if (! array_key_exists('tools', $payload)) {
            return $response;
        }

        return $this->reshape($response, ['result' => [
            'tools' => $payload['tools'],
            'content' => [['type' => 'text', 'text' => (string) json_encode($payload)]],
        ]]);
    }

    /**
     * Call one business tool by name, through cmf_call_tool. The answer is
     * reshaped into the business tool's own tools/call result (isError plus one
     * text part) so tests keep asserting the tool's behaviour and message.
     */
    protected function callMcpTool(string $token, string $tool, array $arguments): TestResponse
    {
        $response = $this->mcpRpc($token, 'tools/call', [
            'name' => 'cmf_call_tool',
            'arguments' => ['tool_name' => $tool, 'arguments' => $arguments],
        ]);
        $payload = $this->mcpPayload($response);

        if (! array_key_exists('ok', $payload)) {
            return $response;
        }

        $result = $payload['result'] ?? [];
        $text = $payload['ok'] === true
            ? (string) json_encode($result)
            : (string) (is_array($result) && is_string($result['text'] ?? null) ? $result['text'] : ($payload['message'] ?? ''));

        return $this->reshape($response, ['result' => [
            'isError' => $payload['ok'] !== true,
            'content' => [['type' => 'text', 'text' => $text]],
        ]]);
    }

    /**
     * Look up one business tool's full schema through cmf_get_tool_schema.
     * The answer keeps the payload under result.* (found, tool, message).
     */
    protected function getSchema(string $token, string $tool): TestResponse
    {
        $response = $this->mcpRpc($token, 'tools/call', [
            'name' => 'cmf_get_tool_schema',
            'arguments' => ['tool_name' => $tool],
        ]);
        $payload = $this->mcpPayload($response);

        if ($payload === []) {
            return $response;
        }

        return $this->reshape($response, ['result' => $payload]);
    }


    /** @param array<string, mixed> $payload */
    private function reshape(TestResponse $response, array $payload): TestResponse
    {
        return new TestResponse(response()->json($payload, $response->getStatusCode()));
    }

    /** Call a tool exactly as registered with the server, without the CMF entry points. */
    protected function callRegisteredTool(string $token, string $tool, array $arguments = []): TestResponse
    {
        return $this->mcpRpc($token, 'tools/call', ['name' => $tool, 'arguments' => $arguments]);
    }

    /** List the tools exactly as registered with the server, without the CMF entry points. */
    protected function listRegisteredTools(string $token): TestResponse
    {
        return $this->mcpRpc($token, 'tools/list');
    }

    /** @return array<string, string> */
    protected function consentNonceField(TestResponse $response): array
    {
        $nonce = $this->consentForm($response)['consent_nonce'] ?? null;

        return is_string($nonce) && $nonce !== '' ? ['consent_nonce' => $nonce] : [];
    }
}
