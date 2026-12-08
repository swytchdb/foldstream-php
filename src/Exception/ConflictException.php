<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A request that cannot be carried out as things stand (409).
 */
final class ConflictException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Conflict;
    }
}
