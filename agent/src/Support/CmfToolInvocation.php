<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

/** Marks only the nested business-tool call made by the fixed CMF MCP entry point. */
final class CmfToolInvocation
{
    public static function active(): bool { return app()->bound(self::class) && ProtectServerTools::servesFixedEntry(); }
    public static function run(callable $callback): mixed
    {
        $container = app();
        $bound = $container->bound(self::class);
        $previous = $bound ? $container->make(self::class) : null;
        $container->instance(self::class, new self);
        try { return $callback(); }
        finally {
            if ($bound) { $container->instance(self::class, $previous); }
            else { $container->forgetInstance(self::class); }
        }
    }
}
