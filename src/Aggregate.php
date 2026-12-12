<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * An aggregate's definition.
 */
final class Aggregate
{
    /**
     * @param list<string> $breakout     The fields the aggregate is broken out by; empty without a breakout.
     * @param string       $expression   The definition in one line, such as "sum(purchase.value) by shop_id".
     * @param bool         $backfilling  The events from before it was created have not been added to its value yet.
     * @param int|null     $combinations How many combinations of breakout values hold a value; only with a breakout.
     * @param int          $createdBy    The console user who created it, or 0 for a backend key.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $event,
        public readonly AggregateMethod $method,
        public readonly ?string $field,
        public readonly ?FieldType $type,
        public readonly array $breakout,
        public readonly string $expression,
        public readonly bool $backfilling,
        public readonly ?int $combinations,
        public readonly \DateTimeImmutable $createdAt,
        public readonly int $createdBy,
        public readonly ?array $series = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data The aggregate as the HTTP API renders it.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            series: $data['series'] ?? null,
            id: (string) $data['id'],
            name: (string) $data['name'],
            event: (string) $data['event'],
            method: AggregateMethod::from((string) $data['method']),
            field: isset($data['field']) ? (string) $data['field'] : null,
            type: isset($data['type']) ? FieldType::from((string) $data['type']) : null,
            breakout: array_map(strval(...), array_values((array) ($data['breakout'] ?? []))),
            expression: (string) ($data['expression'] ?? ''),
            backfilling: (bool) ($data['backfilling'] ?? false),
            combinations: isset($data['combinations']) ? (int) $data['combinations'] : null,
            createdAt: new \DateTimeImmutable((string) $data['created_at']),
            createdBy: (int) ($data['created_by'] ?? 0),
        );
    }
}
