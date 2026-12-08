<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * A funnel or a funnel template, with its completions.
 */
final class Funnel
{
    /**
     * @param list<string>         $discriminators The event fields that say who is moving through the funnel.
     * @param list<string>         $parameters     Empty unless the funnel is a template.
     * @param list<FunnelStep>     $steps
     * @param list<int>            $completions    How many times each step has been completed. A template counts
     *                                             nothing itself.
     * @param list<FunnelInstance> $instances      A template's instances, oldest first, each with its completions.
     * @param int                  $createdBy      The console user who created it, or 0 for a backend key.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $discriminators,
        public readonly array $parameters,
        public readonly array $steps,
        public readonly array $completions,
        public readonly array $instances,
        public readonly \DateTimeImmutable $createdAt,
        public readonly int $createdBy,
    ) {
    }

    /**
     * Whether the funnel is a template, to be instantiated rather than read.
     */
    public function isTemplate(): bool
    {
        return $this->parameters !== [];
    }

    /**
     * @param array<array-key, mixed> $data The funnel as the HTTP API renders it.
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            name: (string) $data['name'],
            discriminators: array_map(strval(...), array_values((array) ($data['discriminators'] ?? []))),
            parameters: array_map(strval(...), array_values((array) ($data['parameters'] ?? []))),
            steps: array_map(FunnelStep::fromArray(...), array_values((array) ($data['steps'] ?? []))),
            completions: array_map(intval(...), array_values((array) ($data['completions'] ?? []))),
            instances: array_map(
                static fn (array $instance): FunnelInstance => FunnelInstance::fromArray($instance),
                array_values((array) ($data['instances'] ?? [])),
            ),
            createdAt: new \DateTimeImmutable((string) $data['created_at']),
            createdBy: (int) ($data['created_by'] ?? 0),
        );
    }
}
