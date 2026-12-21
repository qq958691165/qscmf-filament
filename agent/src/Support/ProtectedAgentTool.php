<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Packstub\Agents\Facades\Agents;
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

    /**
     * CMF 四个固定入口用的资格判定：只看角色，不看令牌形态。
     *
     * shouldRegister() 必须保持 vendor 口径，因为同一个包装类也用于应用自己挂载的
     * vendor 服务器（/custom-mcp 之类），那里仍按 read/write 与 tool:{name} 过滤。
     * CMF 入口的令牌层由本类 callRefusal() 统一放行，所以这里只保留角色这一层。
     */
    public function eligibleForEntryPoint(): bool
    {
        return self::supports($this->tool()::class) && Agents::allows($this->tool()->ability());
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

    /**
     * 令牌层不设限：CMF 访问令牌只证明身份，工具资格每次按当前角色、租户、可用性与
     * 业务 Policy 现算（角色层 callRefusal、执行层 Gate/Policy 都仍然生效）。
     *
     * 不复用被包装工具的结果，是因为 vendor 的 AgentTool::tokenRefusal() 仍按旧形态
     * 拦截（read 令牌看不见写工具、tool:{name} 逐工具点名）；CMF 自己的工具子类也已
     * 统一改为不设限。
     */
    public function tokenRefusal(): ?string
    {
        return null;
    }

    protected function callRefusal(): ?array
    {
        if (($refusal = $this->tokenRefusal()) !== null) {
            return [$refusal, 'token'];
        }

        // 复现 vendor 的租户/角色两层拦截，但不复现它的令牌层：vendor
        // AgentTool::callRefusal() 的最后一步是自身的 tokenRefusal()，会按
        // read/write 与 tool:{name} 拦截普通 OAuth/设备令牌。这里只跳过令牌层，
        // 包装非 CmfAgentTool 的业务工具时同样按当前角色现算。
        if (($refusal = self::membershipRefusal()) !== null) {
            return [$refusal, 'workspace'];
        }

        return Agents::allows($this->ability()) ? null : [self::refusal(), 'role'];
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
