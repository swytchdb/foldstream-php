<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * Input that cannot be used (422), refused by the API or by the client before sending.
 */
final class InvalidException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Invalid;
    }
}
