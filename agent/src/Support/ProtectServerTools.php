<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Closure;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Packstub\Agents\Mcp\AgentServer;
use Packstub\Agents\Mcp\AgentTool;
use Quansitech\Cmf\Agent\Mcp\CmfAgentServer;
use Quansitech\Cmf\Agent\Mcp\Tools\SystemTool;
use ReflectionClass;
use ReflectionProperty;

final class ProtectServerTools
{
    private const METHODS = [ProtectedListTools::class, ProtectedCallTool::class, ProtectedListResources::class, ProtectedReadResource::class, ProtectedListResourceTemplates::class, ProtectedListPrompts::class, ProtectedGetPrompt::class];

    private const SERVER_ATTRIBUTE = self::class.'.server';

    public static function apply(AgentServer $server): void
    {
        if (app()->bound('request')) {
            request()->attributes->set(self::SERVER_ATTRIBUTE, $server);
        }

        $property = new ReflectionProperty($server, 'transport');
        $transport = $property->getValue($server);

        if (! $transport instanceof HttpTransport || $transport instanceof AgentHttpTransport) {
            return;
        }

        $property->setValue($server, new AgentHttpTransport($transport, static function (Closure $receive, string $message) use ($server, $property, $transport): void {
            $property->setValue($server, $transport);
            self::dispatch($server, $receive, $message);
        }));
    }

    /**
     * Whether the server handling this request is the fixed CMF entry point.
     *
     * SystemTool subclasses (the four fixed entry points, including
     * cmf_call_tool) rely on CmfToolInvocation bypassing the token read-only
     * guard, so they must never be exposed or honoured on a host-mounted
     * AgentServer.
     */
    public static function servesFixedEntry(): bool
    {
        if (! app()->bound('request')) {
            return false;
        }

        return request()->attributes->get(self::SERVER_ATTRIBUTE) instanceof CmfAgentServer;
    }

    private static function dispatch(AgentServer $server, Closure $receive, string $message): void
    {
        // Keep the original container keys while intercepting stock method registrations after boot.
        $property = new ReflectionProperty($server, 'methods');
        $methods = $property->getValue($server);
        $stockMethods = [];

        foreach (self::METHODS as $wrapper) {
            $name = $wrapper::RPC_METHOD;
            $registered = $methods[$name] ?? null;

            if ($registered === null || is_a($registered, $wrapper, true)) {
                continue;
            }

            // Read scope must cover the method actually registered, not only Laravel's stock handler.
            if (str_starts_with($name, 'resources/') || str_starts_with($name, 'prompts/') || self::isStockRegistration($registered, $wrapper::STOCK_HANDLER)) {
                $stockMethods[$name] = $registered;
                $server->addMethod($name, $wrapper);
            }
        }

        if ($stockMethods === []) {
            $receive($message);

            return;
        }

        $attributes = request()->attributes;
        $previous = $attributes->get(ProtectedToolMethod::class);
        $attributes->set(ProtectedToolMethod::class, $stockMethods);

        try {
            $receive($message);
        } finally {
            foreach ($stockMethods as $name => $registered) {
                $server->addMethod($name, $registered);
            }

            if ($previous === null) {
                $attributes->remove(ProtectedToolMethod::class);
            } else {
                $attributes->set(ProtectedToolMethod::class, $previous);
            }
        }
    }

    private static function isStockRegistration(string $registered, string $stock): bool
    {
        $resolved = app()->getAlias($registered);

        return strcasecmp(ltrim($resolved, '\\'), $stock) === 0
            || (class_exists($resolved, false) && (new ReflectionClass($resolved))->getName() === $stock);
    }

    public static function context(ServerContext $context): ServerContext
    {
        // Laravel has already booted the server, built this context, and bound the MCP request.
        $context = clone $context;
        $property = new ReflectionProperty(ServerContext::class, 'tools');
        $tools = [];

        foreach ($property->getValue($context) as $key => $entry) {
            if (is_array($entry) && $key === ToolSearch::class) {
                $tools[$key] = self::catalog($entry);

                continue;
            }

            $protected = self::protect($entry);

            if ($protected !== null) {
                $tools[$key] = $protected;

                continue;
            }

            // The four fixed CMF entry points are plain tools on purpose: they
            // must answer before a person has signed in, and only the fixed
            // CMF server may expose them. Every other tool a packstub server
            // could not protect is left out, as before.
            $class = is_object($entry) ? $entry::class : $entry;

            if (self::servesFixedEntry() && is_string($class) && is_a($class, SystemTool::class, true)) {
                $tools[$key] = $entry;
            }
        }

        $property->setValue($context, $tools);

        return $context;
    }

    /** @return list<AgentTool> */
    private static function catalog(array $entries): array
    {
        $tools = [];

        foreach ($entries as $entry) {
            if (($tool = self::protect($entry)) !== null) {
                $tools[] = $tool;
            }
        }

        return $tools;
    }

    private static function protect(mixed $entry): ?AgentTool
    {
        $class = is_object($entry) ? $entry::class : $entry;

        if (! is_string($class) || ! ProtectedAgentTool::supports($class)) {
            return null;
        }

        return ProtectedAgentTool::forExecution($entry);
    }
}
