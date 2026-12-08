<?php

declare(strict_types=1);

namespace Foldstream\Tests;

use Foldstream\Http\Response;
use Foldstream\Http\Transport;

/**
 * A Foldstream that answers from a script and remembers what it was asked.
 */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    /** @var list<array{url: string, headers: array<string, string>}> */
    public array $streams = [];

    /** @var list<Response|\Throwable> */
    private array $answers = [];

    /** @var list<\Closure(): \Generator> */
    private array $connections = [];

    public function answer(int $status, string $body = ''): self
    {
        $this->answers[] = new Response($status, $body);

        return $this;
    }

    public function fail(\Throwable $error): self
    {
        $this->answers[] = $error;

        return $this;
    }

    /**
     * Queues what the next stream connection does: a function returning the generator Transport::stream() would.
     *
     * @param \Closure(): \Generator $connection
     */
    public function connection(\Closure $connection): self
    {
        $this->connections[] = $connection;

        return $this;
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $answer = array_shift($this->answers) ?? throw new \LogicException("No answer queued for $method $url");
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    public function stream(string $url, array $headers, float $idleTimeout): \Generator
    {
        $this->streams[] = ['url' => $url, 'headers' => $headers];
        $connection = array_shift($this->connections) ?? throw new \LogicException("No connection queued for $url");

        return $connection();
    }

    /**
     * The decoded JSON body of a request.
     *
     * @return array<array-key, mixed>
     */
    public function json(int $request): array
    {
        return json_decode((string) $this->requests[$request]['body'], true, 32, \JSON_THROW_ON_ERROR);
    }
}
