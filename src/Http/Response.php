<?php

declare(strict_types=1);

namespace Foldstream\Http;

/**
 * An HTTP answer, as far as the SDK needs it.
 */
final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
    ) {
    }
}
