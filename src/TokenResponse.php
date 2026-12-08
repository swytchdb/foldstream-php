<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * What a token endpoint answers: hand its parts to your framework's response, or call send().
 */
final class TokenResponse
{
    /**
     * @param array<string, string> $headers
     * @param string                $body    JSON.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /**
     * Writes the answer as the current request's response, for an application without a framework.
     */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        echo $this->body;
    }
}
