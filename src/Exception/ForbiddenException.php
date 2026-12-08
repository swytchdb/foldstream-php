<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A key that does not allow this, or a plan that allows no more of what is being created (403).
 */
final class ForbiddenException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Forbidden;
    }
}
