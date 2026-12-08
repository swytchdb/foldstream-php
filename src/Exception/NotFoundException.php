<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * Something the project does not have (404).
 */
final class NotFoundException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::NotFound;
    }
}
