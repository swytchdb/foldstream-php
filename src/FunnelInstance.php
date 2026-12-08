<?php

declare(strict_types=1);

namespace Foldstream;

/**
 * A funnel template with its parameters given values: a funnel of its own, read, streamed and named in tokens by
 * its ID.
 */
final class FunnelInstance
{
    /**
     * @param string         $id          "<template>.<digest of the values>".
     * @param list<string>   $arguments   The values of the template's parameters, in the parameters' order.
     * @param list<int>|null $completions Set where instances are listed with their template.
     * @param bool|null      $created     Whether Funnels::instantiate() made the instance, as opposed to finding
     *                                    it; null anywhere else.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $template,
        public readonly array $arguments,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?array $completions = null,
        public readonly ?bool $created = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data The instance as the HTTP API renders it.
     */
    public static function fromArray(array $data, ?bool $created = null): self
    {
        return new self(
            id: (string) $data['id'],
            template: (string) $data['template'],
            arguments: array_map(strval(...), array_values((array) ($data['arguments'] ?? []))),
            createdAt: new \DateTimeImmutable((string) $data['created_at']),
            completions: isset($data['completions'])
                ? array_map(intval(...), array_values((array) $data['completions']))
                : null,
            created: $created,
        );
    }
}
