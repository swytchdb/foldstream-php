<?php

declare(strict_types=1);

namespace Foldstream\Internal;

/**
 * Renders values as the text Foldstream stores.
 *
 * @internal
 */
final class Values
{
    /**
     * One value as text: strings as they are, numbers in plain decimal, booleans as true or false, dates in
     * RFC 3339 and backed enums by their value. Null for what has no such form.
     */
    public static function scalar(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => self::float($value),
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.v\Z'),
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \Stringable => (string) $value,
            default => null,
        };
    }

    /**
     * A property's value as the texts to send: one for a scalar, one per element for a list, none for null.
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException for a value that cannot be sent
     */
    public static function list(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            return [self::scalar($value) ?? throw new \InvalidArgumentException(
                'a ' . get_debug_type($value) . ' cannot be sent'
            )];
        }
        $out = [];
        foreach ($value as $element) {
            if ($element === null) {
                continue;
            }
            $out[] = self::scalar($element) ?? throw new \InvalidArgumentException(
                'a ' . get_debug_type($element) . ' cannot be sent'
            );
        }

        return $out;
    }

    /**
     * The values that pick one combination of an aggregate with a breakout.
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException for a value that has no text form
     */
    public static function breakout(array $values): array
    {
        $out = [];
        foreach ($values as $value) {
            $out[] = self::scalar($value) ?? throw new \InvalidArgumentException(
                'a ' . get_debug_type($value) . ' is not a breakout value'
            );
        }

        return $out;
    }

    private static function float(float $value): ?string
    {
        if (!is_finite($value)) {
            return null;
        }
        // A whole number is sent without a fraction, so that 42.0 names the same breakout value as 42.
        if (floor($value) === $value && abs($value) < 1e15) {
            return (string) (int) $value;
        }
        // json_encode gives the shortest text that reads back as the same number.
        $text = (string) json_encode($value);
        if (stripos($text, 'e') === false) {
            return $text;
        }
        $text = sprintf('%.40F', $value);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
