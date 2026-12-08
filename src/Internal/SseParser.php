<?php

declare(strict_types=1);

namespace Foldstream\Internal;

/**
 * Reads server-sent events from a body that arrives in pieces.
 *
 * @internal
 */
final class SseParser
{
    /** Seconds the server last asked a client to wait before reconnecting, if it has. */
    public ?float $retry = null;

    private string $buffer = '';
    private string $event = '';
    /** @var list<string> */
    private array $data = [];

    /**
     * Takes the next piece of the body and returns the events it completes, each as [name, data].
     *
     * @return list<array{string, string}>
     */
    public function push(string $chunk): array
    {
        $this->buffer .= $chunk;
        $events = [];
        while (($end = strpos($this->buffer, "\n")) !== false) {
            $line = rtrim(substr($this->buffer, 0, $end), "\r");
            $this->buffer = substr($this->buffer, $end + 1);
            if ($line === '') {
                if ($this->event !== '' || $this->data !== []) {
                    $events[] = [$this->event, implode("\n", $this->data)];
                }
                $this->event = '';
                $this->data = [];
                continue;
            }
            if ($line[0] === ':') {
                continue;
            }
            $colon = strpos($line, ':');
            $field = $colon === false ? $line : substr($line, 0, $colon);
            $value = $colon === false ? '' : substr($line, $colon + 1);
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            switch ($field) {
                case 'event':
                    $this->event = $value;
                    break;
                case 'data':
                    $this->data[] = $value;
                    break;
                case 'retry':
                    if (ctype_digit($value)) {
                        $this->retry = (int) $value / 1000;
                    }
                    break;
            }
        }

        return $events;
    }
}
