<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\FoldstreamException;
use Foldstream\Exception\InvalidException;
use Foldstream\Internal\Values;

/**
 * Manages a project's funnels, funnel templates and their instances. Reach it as $client->funnels.
 */
final class Funnels
{
    /**
     * @internal
     */
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Every funnel and template of the project, oldest first, with completions; templates with their instances.
     *
     * @return list<Funnel>
     *
     * @throws FoldstreamException
     */
    public function list(): array
    {
        return array_map(
            static fn (array $data): Funnel => Funnel::fromArray($data),
            array_values($this->client->request('GET', '/funnels') ?? []),
        );
    }

    /**
     * Defines a funnel, or with $parameters a funnel template. A funnel cannot be changed afterwards, only
     * deleted.
     *
     *     $checkout = $foldstream->funnels->create(
     *         name: 'Checkout',
     *         discriminators: ['user_id'],
     *         steps: [
     *             FunnelStep::within('1h', 'views'),
     *             FunnelStep::within('7d', 'purchases'),
     *         ],
     *     );
     *
     * A ForbiddenException means the organization's plan allows no more funnels. A ConflictException means
     * others were changing the organization at the same moment, and the call can be made again.
     *
     * @param string           $name           For people.
     * @param list<string>     $discriminators The event fields that say who is moving through the funnel, such as
     *                                         'user_id'; one to eight of them.
     * @param list<FunnelStep> $steps          2 to 32 steps, in order.
     * @param list<string>     $parameters     Breakout fields whose values the steps leave open, such as
     *                                         'shop_id'. They make a template: it counts nothing itself, and
     *                                         instantiate() makes a funnel of it for one shop.
     *
     * @throws FoldstreamException
     */
    public function create(string $name, array $discriminators, array $steps, array $parameters = []): Funnel
    {
        $body = ['name' => $name, 'discriminators' => array_values($discriminators)];
        if ($parameters !== []) {
            $body['parameters'] = array_values($parameters);
        }
        $body['steps'] = [];
        foreach ($steps as $step) {
            if (!$step instanceof FunnelStep) {
                throw new InvalidException('Each step is a FunnelStep; make one with FunnelStep::within().');
            }
            $body['steps'][] = $step->jsonSerialize();
        }

        return Funnel::fromArray($this->client->request('POST', '/funnels', $body) ?? []);
    }

    /**
     * Removes a funnel and discards its completions. With an instance's ID it deletes that instance alone; with a
     * template's, the template and every instance of it.
     *
     * @throws FoldstreamException
     */
    public function delete(string $id): void
    {
        if ($id === '') {
            throw new InvalidException('Name the funnel to delete.');
        }
        $this->client->request('DELETE', '/funnels/' . rawurlencode($id));
    }

    /**
     * Gives each of a template's parameters a value, which makes a funnel of its own with its own completions.
     * The same template and values are always the same instance, so call this whenever the instance's ID is
     * needed; the instance's $created says whether this call made it.
     *
     *     $instance = $foldstream->funnels->instantiate($template->id, ['shop_id' => 42]);
     *     $steps = $foldstream->funnel($instance->id)->read();
     *
     * @param array<string, string|int|float|bool|\Stringable|\BackedEnum|\DateTimeInterface> $values A value for
     *        each of the template's parameters, by parameter name.
     *
     * @throws FoldstreamException
     */
    public function instantiate(string $template, array $values): FunnelInstance
    {
        if ($template === '') {
            throw new InvalidException('Name the template to instantiate.');
        }
        $texts = [];
        foreach ($values as $name => $value) {
            $texts[(string) $name] = Values::scalar($value) ?? throw new InvalidException(
                sprintf('Parameter "%s": a %s is not a value.', $name, get_debug_type($value)),
            );
        }
        $data = $this->client->request(
            'POST',
            '/funnels/' . rawurlencode($template) . '/instances',
            ['values' => (object) $texts],
            $status,
        );

        return FunnelInstance::fromArray($data ?? [], $status === 201);
    }
}
