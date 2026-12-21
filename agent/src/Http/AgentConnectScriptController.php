<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Http;

use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** Serves the official, copyable integration script from the public guide. */
final class AgentConnectScriptController
{
    public function __invoke(): SymfonyResponse
    {
        $path = __DIR__.'/../../resources/scripts/agent-connect.py';

        return response(
            file_get_contents($path),
            200,
            [
                'Content-Type' => 'text/x-python; charset=utf-8',
                'Content-Disposition' => 'inline; filename="agent-connect.py"',
                'X-Content-Type-Options' => 'nosniff',
            ],
        )->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }
}
