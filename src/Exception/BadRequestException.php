<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A request the API could not read (400).
 */
final class BadRequestException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::BadRequest;
    }
}
