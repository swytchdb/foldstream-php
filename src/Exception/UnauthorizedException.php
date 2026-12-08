<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A missing, unknown or revoked key (401).
 */
final class UnauthorizedException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Unauthorized;
    }
}
