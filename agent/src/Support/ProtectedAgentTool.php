<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\CmfAgentTool;
use ReflectionMethod;

/** Preserves the original metadata and authorization while replacing its response handling. */
final class ProtectedAgentTool extends AgentTool
{
    use HandlesToolResponses {
        handle as private handleStandard;
    }

    private function __construct(private AgentTool|string $tool) {}

    public static function supports(string $class): bool
    {
        return is_a($class, CmfAgentTool::class, true)
            || is_a($class, self::class, true)
            || self::usesStandardHandler($class);
    }

    /** @param  AgentTool|class-string<AgentTool>  $tool */
    public static function forExecution(AgentTool|string $tool): AgentTool
    {
        return $tool instanceof CmfAgentTool || $tool instanceof self ? $tool : new self($tool);
    }

    public function handle(Request $request): Response
    {
        $tool = $this->tool();

        return $tool instanceof CmfAgentTool || $tool instanceof self
            ? $tool->handle($request)
            : $this->handleStandard($request);
    }

    private function tool(): AgentTool
    {
        // Match Laravel's lazy resolution of the configured ToolSearch catalog.
        return $this->tool = is_string($this->tool) ? app($this->tool) : $this->tool;
    }

    private static function usesStandardHandler(string $class): bool
    {
        return is_a($class, AgentTool::class, true)
            && (new ReflectionMethod($class, 'handle'))->getDeclaringClass()->getName() === AgentTool::class;
    }

    public function name(): string
    {
        return $this->tool()->name();
    }

    public function title(): string
    {
        return $this->tool()->title();
    }

    public function description(): string
    {
        return $this->tool()->description();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool()->schema($schema);
    }

    public function annotations(): array
    {
        return $this->tool()->annotations();
    }

    public function toArray(): array
    {
        return $this->tool()->toArray();
    }

    public function toMethodCall(): array
    {
        return $this->tool()->toMethodCall();
    }

    public function ability(): ?string
    {
        return $this->tool()->ability();
    }

    public function shouldRegister(): bool
    {
        $tool = $this->tool();

        return self::supports($tool::class) && $this->tokenRefusal() === null && $tool->eligibleForRegistration();
    }

    public function isReadOnly(): bool
    {
        return $this->tool()->isReadOnly();
    }

    public function describe(array $arguments): ?string
    {
        return $this->tool()->describe($arguments);
    }

    public function preview(array $arguments): array
    {
        return $this->tool()->preview($arguments);
    }

    protected function responseTool(): AgentTool
    {
        return $this->tool();
    }

    public function tokenRefusal(): ?string
    {
        $token = self::accessToken();

        if ($this->isReadOnly() && $token !== null && ! $token->can('read')) {
            return '该访问令牌没有 read 权限，不能调用只读工具。';
        }

        return $this->tool()->tokenRefusal();
    }

    protected function callRefusal(): ?array
    {
        if (($refusal = $this->tokenRefusal()) !== null) {
            return [$refusal, 'token'];
        }

        return self::usesStandardHandler($this->tool()::class) ? $this->tool()->callRefusal() : ['工具不可用。', 'role'];
    }

    protected function refused(Request $request, string $refusal, string $by): Response
    {
        return self::usesStandardHandler($this->tool()::class) ? $this->tool()->refused($request, $refusal, $by) : Response::error($refusal);
    }

    protected function run(Request $request): array
    {
        return $this->tool()->run($request);
    }
}
