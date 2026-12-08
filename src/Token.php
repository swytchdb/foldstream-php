<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * A browser token as the API answers. It encodes to the JSON the JavaScript SDK expects from a token endpoint, so
 * it can be sent to the page as it is.
 */
final class Token implements \JsonSerializable
{
    /**
     * @param \DateTimeImmutable $expiresAt When to ask for a fresh token.
     */
    public function __construct(
        public readonly string $token,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * @return array{token: string, expires_at: string}
     */
    public function jsonSerialize(): array
    {
        return ['token' => $this->token, 'expires_at' => $this->expiresAt->format(\DATE_RFC3339_EXTENDED)];
    }
}
