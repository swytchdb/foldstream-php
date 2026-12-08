<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\FoldstreamException;

/**
 * One aggregate result, to read once or to follow. Get one from Client::aggregate().
 */
final class LiveAggregate
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Client $client,
        /** The reference the result is read by, for use in a Query or a token. */
        public readonly AggregateRef $ref,
    ) {
    }

    /**
     * The aggregate's current value.
     *
     * @throws FoldstreamException
     */
    public function read(): int|float
    {
        return $this->client->read(new Query([$this->ref]))->value($this->ref) ?? 0;
    }

    /**
     * Yields the aggregate's value now and again each time it changes; see Client::stream().
     *
     * @param float|null $timeout Seconds after which the stream ends quietly; null for no end.
     *
     * @return \Generator<int, int|float, mixed, void>
     *
     * @throws FoldstreamException
     */
    public function stream(?float $timeout = null): \Generator
    {
        foreach ($this->client->stream(new Query([$this->ref]), $timeout) as $results) {
            $value = $results->value($this->ref);
            if ($value !== null) {
                yield $value;
            }
        }
    }
}
