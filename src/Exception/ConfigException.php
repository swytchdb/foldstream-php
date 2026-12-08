<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * A client that cannot do what was asked as it is configured, such as one with no backend key.
 */
final class ConfigException extends FoldstreamException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::Config;
    }
}
