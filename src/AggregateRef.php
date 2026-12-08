<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Internal\Values;

/**
 * Names one aggregate result: an aggregate by its ID, or, for an aggregate with a breakout, the one combination
 * of breakout values to read. An aggregate with a breakout has no single value, so its reference holds one value
 * per breakout field, in the order the definition lists them.
 */
final class AggregateRef implements \Stringable
{
    /**
     * @param list<string> $breakout
     */
    public function __construct(
        public readonly string $id,
        public readonly array $breakout = [],
    ) {
        if ($id === '' || strpbrk($id, ':,') !== false) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an aggregate ID.', $id));
        }
    }

    /**
     * Names an aggregate result. Breakout values are rendered as text the way Client::track() renders properties,
     * so AggregateRef::of('sold', 42, 'eu') names the combination an event with shop_id=42 and region=eu counts
     * toward.
     */
    public static function of(string $id, string|int|float|bool|\Stringable|\BackedEnum|\DateTimeInterface ...$breakout): self
    {
        return new self($id, Values::breakout($breakout));
    }

    /**
     * Reads a reference as the HTTP API names it, as in "sold:42:eu"; the inverse of casting one to a string.
     */
    public static function parse(string $spec): self
    {
        $parts = explode(':', $spec);

        return new self(array_shift($parts), array_map(urldecode(...), $parts));
    }

    /**
     * Makes a reference of what the SDK takes in its place: a reference, the text the HTTP API names one by, or
     * an array of the ID followed by the breakout values, as in ['sold', 42, 'eu'].
     *
     * @param self|string|array<array-key, mixed> $ref
     */
    public static function from(self|string|array $ref): self
    {
        if ($ref instanceof self) {
            return $ref;
        }
        if (is_string($ref)) {
            return self::parse($ref);
        }
        $ref = array_values($ref);
        if (!is_string($ref[0] ?? null)) {
            throw new \InvalidArgumentException('An aggregate is named by its ID, then one value per breakout field.');
        }

        return new self($ref[0], Values::breakout(array_slice($ref, 1)));
    }

    /**
     * The reference as the HTTP API names it, each breakout value escaped as a query component.
     */
    public function __toString(): string
    {
        $spec = $this->id;
        foreach ($this->breakout as $value) {
            // Spelled exactly as the server spells it, which leaves "~" alone.
            $spec .= ':' . str_replace('%7E', '~', urlencode($value));
        }

        return $spec;
    }
}
