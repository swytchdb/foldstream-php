<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * A set of results read together, or a stream's view of them at one moment. It does not change.
 *
 * Results encodes to the JSON the JavaScript SDK takes as its `initial` option, for seeding a page with values
 * the server has already read.
 */
final class Results implements \JsonSerializable
{
    /**
     * @param array<string, int|float> $aggregates Each aggregate's value, keyed the way the HTTP API names it:
     *        the ID, or "id:value:value" with a breakout.
     * @param array<string, list<int>> $funnels    Each funnel's completions per step, keyed by its ID.
     */
    public function __construct(
        public readonly array $aggregates = [],
        public readonly array $funnels = [],
    ) {
    }

    /**
     * Reads results as the HTTP API renders them.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $aggregates = [];
        foreach (is_array($data['aggregates'] ?? null) ? $data['aggregates'] : [] as $spec => $value) {
            if (!is_int($value) && !is_float($value)) {
                continue;
            }
            // Key each value our own way, so that a lookup does not depend on how the server escapes.
            try {
                $spec = (string) AggregateRef::parse((string) $spec);
            } catch (\InvalidArgumentException) {
            }
            $aggregates[(string) $spec] = $value;
        }
        $funnels = [];
        foreach (is_array($data['funnels'] ?? null) ? $data['funnels'] : [] as $id => $completions) {
            if (is_array($completions)) {
                $funnels[(string) $id] = array_map(intval(...), array_values($completions));
            }
        }

        return new self($aggregates, $funnels);
    }

    /**
     * An aggregate's value, or null if the results hold none. Name a combination of an aggregate with a breakout
     * by its values: value('sold', 42, 'eu').
     */
    public function value(
        AggregateRef|string $aggregate,
        string|int|float|bool|\Stringable|\BackedEnum|\DateTimeInterface ...$breakout,
    ): int|float|null {
        $ref = $aggregate instanceof AggregateRef ? $aggregate : AggregateRef::of($aggregate, ...$breakout);

        return $this->aggregates[(string) $ref] ?? null;
    }

    /**
     * A funnel's completions, one count per step in the order the steps were configured, or null if the results
     * hold none.
     *
     * @return list<int>|null
     */
    public function funnel(string $id): ?array
    {
        return $this->funnels[$id] ?? null;
    }

    /**
     * These results with another set's added, the other's values winning where both hold one.
     */
    public function with(self $other): self
    {
        return new self($other->aggregates + $this->aggregates, $other->funnels + $this->funnels);
    }

    /**
     * @return array{aggregates: object, funnels: object}
     */
    public function jsonSerialize(): array
    {
        // Objects, so that IDs made of digits still encode as keys and not as a list.
        return ['aggregates' => (object) $this->aggregates, 'funnels' => (object) $this->funnels];
    }
}
