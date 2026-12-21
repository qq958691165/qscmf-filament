<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Tests\Feature;

use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Quansitech\Cmf\Agent\Support\TopbarAskButton;
use Quansitech\Cmf\Agent\Tests\Fixtures\Models\TestUser;
use Quansitech\Cmf\Agent\Tests\TestCase;

final class TopbarAskButtonTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): TestUser
    {
        return TestUser::query()->create([
            'name' => 'Topbar actor',
            'email' => 'topbar@example.test',
            'password' => 'test-only',
            'abilities' => [],
        ]);
    }

    private function renderFor(string $path): string
    {
        $request = Request::create($path, 'GET');
        if (str_starts_with($path, '/admin/chat')) {
            $route = null;
            foreach (Route::getRoutes() as $candidate) {
                if (str_starts_with($candidate->uri(), 'admin/chat')) {
                    $route = $candidate;
                    break;
                }
            }
            $this->assertNotNull($route, 'Chat route missing');
            $route->bind($request);
            $request->setRouteResolver(static fn () => $route);
        }
        app()->instance('request', $request);

        return (string) FilamentView::renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE);
    }

    public function test_hidden_url_patterns_match_chat_routes_but_not_similar_paths(): void
    {
        $patterns = TopbarAskButton::hiddenUrlPatterns();
        $this->assertNotEmpty($patterns);

        foreach ($patterns as $pattern) {
            $this->assertStringStartsWith('^', $pattern);
            $this->assertStringEndsWith('$', $pattern);
            $this->assertStringNotContainsString('#', str_replace('\\#', '', $pattern));
        }

        $matches = static function (string $path) use ($patterns): bool {
            foreach ($patterns as $pattern) {
                if (preg_match("\x01".$pattern."\x01", $path) === 1) {
                    return true;
                }
            }

            return false;
        };

        $this->assertTrue($matches('/admin/chat'));
        $this->assertTrue($matches('/admin/chat/123'));
        $this->assertFalse($matches('/admin'));
        $this->assertFalse($matches('/admin/chats'));
    }

    public function test_topbar_button_is_re_evaluated_after_livewire_spa_navigation(): void
    {
        config(['packstub-agents.enabled' => true]);
        $this->actingAs($this->actor(), 'web');
        $this->assertNotNull(Filament::getCurrentPanel());

        $normal = $this->renderFor('/admin');
        $this->assertStringContainsString('cmf-agent-ask', $normal);
        $this->assertStringContainsString('fi-ask-agent', $normal);
        $this->assertStringContainsString('x-on:livewire:navigated.window="sync()"', $normal);
        $this->assertStringContainsString('x-show="! hidden"', $normal);
        $this->assertStringContainsString('hidden: false', $normal);
        $this->assertStringContainsString('x-on:click.prevent', $normal);
        $this->assertStringContainsString('open-agent-drawer', $normal);
        $this->assertStringContainsString('data-cmf-ask-patterns="'.base64_encode(implode("\n", TopbarAskButton::hiddenUrlPatterns())).'"', $normal);

        $chat = $this->renderFor('/admin/chat');
        $this->assertStringContainsString('cmf-agent-ask', $chat);
        $this->assertStringContainsString('hidden: true', $chat);
        $this->assertStringContainsString('x-on:livewire:navigated.window="sync()"', $chat);
        $this->assertStringContainsString('x-show="! hidden"', $chat);

        // Persisted topbar hides the vendor button unconditionally; only our reactive button can show.
        $this->assertStringContainsString('.fi-topbar .fi-ask-agent:not(.cmf-agent-ask)', $chat);
        $this->assertStringContainsString('display: none !important', $chat);
    }

    private function nodeBinary(): string
    {
        $candidates = [];
        $configured = getenv('NODE_BINARY');

        if (is_string($configured) && $configured !== '') {
            $candidates[] = $configured;
        }

        $found = trim((string) shell_exec('command -v node 2>/dev/null'));

        if ($found !== '') {
            $candidates[] = $found;
        }

        $home = (string) ($_SERVER['HOME'] ?? getenv('HOME') ?? '');

        if ($home !== '') {
            $candidates[] = $home.'/.hermes/node/bin/node';
            $candidates[] = $home.'/.fnm/current/bin/node';
            $candidates[] = $home.'/.nvm/current/bin/node';
            foreach ((array) glob($home.'/.nvm/versions/node/*/bin/node') as $candidate) {
                $candidates[] = (string) $candidate;
            }
            foreach ((array) glob($home.'/.fnm/node-versions/*/installation/bin/node') as $candidate) {
                $candidates[] = (string) $candidate;
            }
        }

        $candidates[] = '/usr/local/bin/node';
        $candidates[] = '/usr/bin/node';

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        $this->fail('Node.js runtime is required to verify the topbar Alpine script.');
    }

    public function test_rendered_topbar_button_behaves_under_real_js_regex_semantics(): void
    {
        config(['packstub-agents.enabled' => true]);
        $this->actingAs($this->actor(), 'web');

        $normal = $this->renderFor('/admin');
        $chat = $this->renderFor('/admin/chat');
        $node = $this->nodeBinary();
        $script = dirname(__DIR__).'/js/topbar-ask-button.mjs';
        $this->assertFileExists($script);

        $process = proc_open(
            [$node, $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
        );
        $this->assertIsResource($process);

        fwrite($pipes[0], (string) json_encode(['normal' => $normal, 'chat' => $chat]));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $this->assertSame(0, $exit, "JS regression failed:\n".$stdout."\n".$stderr);
        $this->assertStringContainsString('OK: topbar ask button JS regression', (string) $stdout);
    }
}
