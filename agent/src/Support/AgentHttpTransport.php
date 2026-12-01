<?php

declare(strict_types=1);

namespace Quansitech\Cmf\Agent\Support;

use Closure;
use Illuminate\Http\Response;
use Laravel\Mcp\Server\Transport\HttpTransport;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Installs the method protection after Server::boot() registers the HTTP receiver. */
final class AgentHttpTransport extends HttpTransport
{
    public function __construct(private readonly HttpTransport $transport, private readonly Closure $dispatch) {}

    public function headers(): HeaderBag
    {
        return $this->transport->headers();
    }

    public function onReceive(Closure $handler): void
    {
        // Wait for receipt so even start() overrides can finish registering their methods.
        $this->transport->onReceive(fn (string $message) => ($this->dispatch)($handler, $message));
    }

    public function send(string $message): void
    {
        $this->transport->send($message);
    }

    public function run(): Response|StreamedResponse
    {
        return $this->transport->run();
    }

    public function stream(Closure $stream): void
    {
        $this->transport->stream($stream);
    }
}
