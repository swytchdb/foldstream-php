<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\ConfigException;
use Foldstream\Http\Transport;

/** Store only the explicit export in protected, server-side installation storage. */
final readonly class Credentials
{
    private function __construct(
        public int $organizationId,
        public string $project,
        #[\SensitiveParameter] private string $key,
    ) {
    }

    public static function restore(#[\SensitiveParameter] array $record): self
    {
        if (($record['version'] ?? null) !== 1 || !is_int($record['organization_id'] ?? null)
            || $record['organization_id'] <= 0 || !is_string($record['project'] ?? null)
            || !preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', $record['project'])
            || !is_string($record['key'] ?? null) || !preg_match('/^fsk_[a-zA-Z0-9_-]{43}$/D', $record['key'])) {
            throw new ConfigException('Invalid installation credentials.');
        }
        return new self($record['organization_id'], $record['project'], $record['key']);
    }

    /** @return array{version: int, organization_id: int, project: string, key: string} */
    public function export(): array
    {
        return ['version' => 1, 'organization_id' => $this->organizationId, 'project' => $this->project, 'key' => $this->key];
    }

    public function client(
        string $apiUrl = Client::DEFAULT_API_URL,
        string $collectorUrl = Client::DEFAULT_COLLECTOR_URL,
        ?Transport $transport = null,
    ): Client {
        return new Client($this->project, $this->key, $apiUrl, $collectorUrl, transport: $transport);
    }

    public function __serialize(): array
    {
        throw new \LogicException('Use export() explicitly to persist installation credentials.');
    }

    public function __debugInfo(): array
    {
        return ['organization_id' => $this->organizationId, 'project' => $this->project];
    }
}
