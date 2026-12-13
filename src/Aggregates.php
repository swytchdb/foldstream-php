<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\FoldstreamException;
use Foldstream\Exception\InvalidException;

/**
 * Manages a project's aggregate definitions. Reach it as $client->aggregates.
 */
final class Aggregates
{
    /**
     * @internal
     */
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Every aggregate of the project, oldest first.
     *
     * @return list<Aggregate>
     *
     * @throws FoldstreamException
     */
    public function list(): array
    {
        return array_map(
            static fn (array $data): Aggregate => Aggregate::fromArray($data),
            array_values($this->client->request('GET', '/aggregates') ?? []),
        );
    }

    /**
     * Lists recorded combinations in definition order with their current values.
     * Pass back each cursor until it is "0", even if the page is empty.
     *
     * @return array{rows: list<array{breakout: list<string>, value: int|float}>, cursor: string}
     *
     * @throws FoldstreamException
     */
    public function breakouts(string $id, string $cursor = ''): array
    {
        if ($id === '') {
            throw new InvalidException('Name the aggregate to enumerate.');
        }
        $path = '/aggregates/' . rawurlencode($id) . '/breakouts';
        if ($cursor !== '') {
            $path .= '?cursor=' . rawurlencode($cursor);
        }

        return $this->client->request('GET', $path);
    }

    /**
     * Defines an aggregate. It counts from now on; for an aggregate of a field, the events from before are added
     * some time later, and $backfilling is true until then. An aggregate cannot be changed afterwards, only
     * deleted.
     *
     *     $revenue = $foldstream->aggregates->create(
     *         name: 'Revenue by shop',
     *         event: 'purchase',
     *         field: 'value',
     *         type: FieldType::Decimal,
     *         method: AggregateMethod::Sum,
     *         breakout: ['shop_id'],
     *     );
     *
     * What is created counts toward the organization's plan: a ForbiddenException means the plan allows no more
     * aggregates. A ConflictException means others were changing the organization at the same moment, and the
     * call can be made again.
     *
     * @param string         $name     For people; at most 100 characters.
     * @param string         $event    The event counted. Names match exactly.
     * @param string|null    $field    The event's property to count, add up or count the distinct values of.
     *                                 Without it the aggregate counts the event's occurrences.
     * @param FieldType|null $type     What the field holds. It is never guessed; a sum needs Integer or Decimal.
     * @param list<string>   $breakout Up to five fields, such as 'shop_id'. The aggregate then has one value per
     *                                 combination of their values, and counts only events that carry each of them
     *                                 exactly once.
     *
     * @throws FoldstreamException
     */
    public function create(
        string $name,
        string $event,
        ?string $field = null,
        ?FieldType $type = null,
        AggregateMethod $method = AggregateMethod::Count,
        array $breakout = [],
        ?array $series = null,
    ): Aggregate {
        $body = ['name' => $name, 'event' => $event, 'method' => $method->value];
        if ($series !== null) {
            $body['series'] = $series;
        }
        if ($field !== null) {
            $body['field'] = $field;
        }
        if ($type !== null) {
            $body['type'] = $type->value;
        }
        if ($breakout !== []) {
            $body['breakout'] = array_values($breakout);
        }

        return Aggregate::fromArray($this->client->request('POST', '/aggregates', $body) ?? []);
    }

    /**
     * Removes an aggregate and discards its value, every combination included. It throws a ConflictException
     * while a funnel's step names the aggregate: delete the funnel first.
     *
     * @throws FoldstreamException
     */
    public function delete(string $id): void
    {
        if ($id === '') {
            throw new InvalidException('Name the aggregate to delete.');
        }
        $this->client->request('DELETE', '/aggregates/' . rawurlencode($id));
    }
}
