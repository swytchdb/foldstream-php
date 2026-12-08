<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A request that got no answer: a transport failure or a timeout.
 */
final class NetworkException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Network;
    }
}
