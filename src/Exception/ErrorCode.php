<?php

declare(strict_types=1);

namespace Foldstream\Exception;

/**
 * How a failure is classified. The values are the codes every Foldstream SDK uses.
 */
enum ErrorCode: string
{
    case Network = 'network';
    case Config = 'config';
    case BadRequest = 'bad_request';
    case Unauthorized = 'unauthorized';
    case Forbidden = 'forbidden';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case Invalid = 'invalid';
    case Server = 'server';
}
