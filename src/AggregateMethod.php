<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * How an aggregate turns events into a number.
 */
enum AggregateMethod: string
{
    /** Counts the event's occurrences, or with a field the values of that field. */
    case Count = 'count';
    /** Counts the distinct values of a field. */
    case CountDistinct = 'count_distinct';
    /** Adds up an integer or decimal field. */
    case Sum = 'sum';
}
