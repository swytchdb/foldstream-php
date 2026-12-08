<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * One step of a funnel.
 */
final class FunnelStep implements \JsonSerializable
{
    /** The longest a completion may stand: 28 days. */
    public const MAX_WINDOW_SECONDS = 2_419_200;

    private const UNITS = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400];

    /**
     * @param list<AggregateRef> $results       The aggregate results that complete the step: an event that counts
     *                                          toward any one of them does.
     * @param int                $windowSeconds How long a completion of this step stands: the time there is to
     *                                          complete the next step, and the time before the same discriminator
     *                                          values can complete this one again.
     */
    public function __construct(
        public readonly array $results,
        public readonly int $windowSeconds,
    ) {
        if ($results === []) {
            throw new \InvalidArgumentException('A funnel step names at least one aggregate.');
        }
        if ($windowSeconds < 1 || $windowSeconds > self::MAX_WINDOW_SECONDS) {
            throw new \InvalidArgumentException('A funnel step\'s window is from 1 second to 28 days.');
        }
    }

    /**
     * A step completed within $window by an event that counts toward any one of $results.
     *
     *     FunnelStep::within('1h', ['views', 42])
     *     FunnelStep::within('7d', ['purchases', 42], ['refunds', 42])
     *
     * In a funnel template, leave the value of each parameter empty: ['views', ''].
     *
     * @param int|string|\DateInterval               $window  Seconds, text such as '90s', '30m', '12h' or '7d',
     *                                                         or an interval.
     * @param AggregateRef|string|array<array-key, mixed> ...$results Each as an AggregateRef, as an array of the ID
     *                                                         and its breakout values, or as the HTTP API names it.
     */
    public static function within(int|string|\DateInterval $window, AggregateRef|string|array ...$results): self
    {
        return new self(array_map(AggregateRef::from(...), array_values($results)), self::seconds($window));
    }

    /**
     * @param array<array-key, mixed> $data The step as the HTTP API renders it.
     */
    public static function fromArray(array $data): self
    {
        $results = [];
        foreach ((array) ($data['results'] ?? []) as $result) {
            $results[] = new AggregateRef(
                (string) $result['aggregate'],
                array_map(strval(...), array_values((array) ($result['breakout'] ?? []))),
            );
        }

        return new self($results, (int) $data['window_seconds']);
    }

    /**
     * @return array{results: list<array{aggregate: string, breakout?: list<string>}>, window_seconds: int}
     */
    public function jsonSerialize(): array
    {
        $results = [];
        foreach ($this->results as $ref) {
            $results[] = ['aggregate' => $ref->id] + ($ref->breakout === [] ? [] : ['breakout' => $ref->breakout]);
        }

        return ['results' => $results, 'window_seconds' => $this->windowSeconds];
    }

    private static function seconds(int|string|\DateInterval $window): int
    {
        if (is_int($window)) {
            return $window;
        }
        if ($window instanceof \DateInterval) {
            $start = new \DateTimeImmutable('@0');

            return $start->add($window)->getTimestamp();
        }
        if (preg_match('/^(\d+)([smhd])$/', $window, $match) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" is not a length of time: use seconds, or text such as \'30m\', \'12h\' or \'7d\'.',
                $window,
            ));
        }

        return (int) $match[1] * self::UNITS[$match[2]];
    }
}
