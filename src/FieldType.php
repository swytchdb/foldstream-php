<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * The type declared for a field an aggregate reads. It is never inferred.
 */
enum FieldType: string
{
    case String = 'string';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
}
