<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * Which results to read or stream.
 */
final class Query
{
    /** How many aggregates and funnels, counted together, one request to the API may name. */
    public const MAX_PER_REQUEST = 100;

    /** @var list<AggregateRef> Each aggregate result once. */
    public readonly array $aggregates;

    /** @var list<string> Each funnel ID once. */
    public readonly array $funnels;

    /**
     * @param iterable<AggregateRef|string|array<array-key, mixed>> $aggregates Each as an AggregateRef, as an
     *        array of the ID and its breakout values (['sold', 42, 'eu']), or as text the way the HTTP API names
     *        it ('sold:42:eu').
     * @param iterable<string> $funnels Funnel IDs. Name an instance of a funnel template by the instance's ID,
     *        not the template's.
     */
    public function __construct(iterable $aggregates = [], iterable $funnels = [])
    {
        $refs = [];
        foreach ($aggregates as $ref) {
            $ref = AggregateRef::from($ref);
            $refs[(string) $ref] = $ref;
        }
        $ids = [];
        foreach ($funnels as $id) {
            if (!is_string($id) || $id === '' || str_contains($id, ',')) {
                throw new \InvalidArgumentException('A funnel is named by its ID.');
            }
            $ids[$id] = $id;
        }
        $this->aggregates = array_values($refs);
        $this->funnels = array_values($ids);
    }

    public function isEmpty(): bool
    {
        return $this->aggregates === [] && $this->funnels === [];
    }

    public function count(): int
    {
        return count($this->aggregates) + count($this->funnels);
    }

    /**
     * Splits the query into ones the API takes in a single request.
     *
     * @return list<self>
     */
    public function chunks(): array
    {
        $aggregates = $this->aggregates;
        $funnels = $this->funnels;
        $out = [];
        while ($aggregates !== [] || $funnels !== []) {
            $a = array_splice($aggregates, 0, self::MAX_PER_REQUEST);
            $f = array_splice($funnels, 0, self::MAX_PER_REQUEST - count($a));
            $out[] = new self($a, $f);
        }

        return $out;
    }

    /**
     * The query as the API's query string.
     */
    public function toQueryString(): string
    {
        $parts = [];
        if ($this->aggregates !== []) {
            $parts[] = 'ids=' . rawurlencode(implode(',', array_map(strval(...), $this->aggregates)));
        }
        if ($this->funnels !== []) {
            $parts[] = 'funnels=' . rawurlencode(implode(',', $this->funnels));
        }

        return implode('&', $parts);
    }
}
