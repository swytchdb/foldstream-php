<?php

declare(strict_types=1);

namespace Foldstream\Http;

use Foldstream\Exception\NetworkException;

/**
 * How the client reaches Foldstream. The SDK ships CurlTransport; implement this to send requests another way,
 * or to fake Foldstream in your own tests.
 */
interface Transport
{
    /**
     * Sends one request and returns its answer, whatever the status.
     *
     * @param array<string, string> $headers
     * @param float                 $timeout Seconds the whole request may take.
     *
     * @throws NetworkException when there is no answer
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response;

    /**
     * Opens a GET request whose answer keeps coming, and yields its body piece by piece as it arrives.
     *
     * While nothing arrives the generator yields an empty string a few times a second, so that the caller gets
     * a turn. If the answer's status is not 200 it yields nothing and returns the Response; when a 200 answer ends,
     * it returns null.
     *
     * @param array<string, string> $headers
     * @param float                 $idleTimeout Seconds the answer may stay silent before it counts as lost.
     *
     * @return \Generator<int, string, mixed, ?Response>
     *
     * @throws NetworkException when the connection fails or goes silent
     */
    public function stream(string $url, array $headers, float $idleTimeout): \Generator;
}
