<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A failure of Foldstream itself (5xx).
 */
final class ServerException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Server;
    }
}
