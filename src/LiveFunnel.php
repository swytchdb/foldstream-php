<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\FoldstreamException;

/**
 * One funnel's completions, to read once or to follow. Get one from Client::funnel().
 */
final class LiveFunnel
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Client $client,
        public readonly string $id,
    ) {
    }

    /**
     * How many times each step has been completed, one count per step in the order the steps were configured.
     *
     * @return list<int>
     *
     * @throws FoldstreamException
     */
    public function read(): array
    {
        return $this->client->read(new Query(funnels: [$this->id]))->funnel($this->id) ?? [];
    }

    /**
     * Yields the funnel's completions now and again each time any step's count changes; see Client::stream().
     *
     * @param float|null $timeout Seconds after which the stream ends quietly; null for no end.
     *
     * @return \Generator<int, list<int>, mixed, void>
     *
     * @throws FoldstreamException
     */
    public function stream(?float $timeout = null): \Generator
    {
        foreach ($this->client->stream(new Query(funnels: [$this->id]), $timeout) as $results) {
            $completions = $results->funnel($this->id);
            if ($completions !== null) {
                yield $completions;
            }
        }
    }
}
