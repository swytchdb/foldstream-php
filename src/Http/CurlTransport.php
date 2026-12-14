<?php

declare(strict_types=1);

namespace Foldstream\Http;

use Foldstream\Exception\ConfigException;
use Foldstream\Exception\NetworkException;

/**
 * The transport the client uses unless given another: the curl extension.
 */
final class CurlTransport implements Transport
{
    private const USER_AGENT = 'foldstream-php';

    private ?\CurlHandle $handle = null;

    public function send(
        string $method,
        string $url,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] ?string $body,
        float $timeout,
    ): Response
    {
        // One handle for all plain requests keeps the connection open between them.
        $ch = $this->handle ??= curl_init() ?: throw new NetworkException('Could not initialize cURL.');
        curl_reset($ch);
        $options = $this->options($method, $url, $headers) + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) max(1, round($timeout * 1000)),
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        self::configure($ch, $options);
        $answer = curl_exec($ch);
        if (!is_string($answer)) {
            throw new NetworkException(curl_error($ch) ?: 'The request failed.');
        }

        return new Response((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer);
    }

    public function stream(string $url, #[\SensitiveParameter] array $headers, float $idleTimeout): \Generator
    {
        $buffer = '';
        $ch = curl_init() ?: throw new NetworkException('Could not initialize cURL.');
        self::configure($ch, $this->options('GET', $url, $headers) + [
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $ch, string $data) use (&$buffer): int {
                $buffer .= $data;

                return strlen($data);
            },
        ]);
        $multi = curl_multi_init();
        $status = curl_multi_add_handle($multi, $ch);
        if ($status !== CURLM_OK) {
            throw new NetworkException(curl_multi_strerror($status) ?? 'Could not start the stream.');
        }
        try {
            $refused = '';
            $heard = microtime(true);
            do {
                $status = curl_multi_exec($multi, $running);
                if ($status !== CURLM_OK) {
                    throw new NetworkException(curl_multi_strerror($status) ?? 'The stream failed.');
                }
                if ($buffer !== '') {
                    $chunk = $buffer;
                    $buffer = '';
                    $heard = microtime(true);
                    if (curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200) {
                        yield $chunk;
                    } else {
                        $refused .= $chunk;
                    }
                    continue;
                }
                if ($running) {
                    if (microtime(true) - $heard > $idleTimeout) {
                        throw new NetworkException('The stream went silent.');
                    }
                    curl_multi_select($multi, 0.25);
                    yield '';
                }
            } while ($running);

            $info = curl_multi_info_read($multi);
            if (is_array($info) && $info['result'] !== CURLE_OK) {
                throw new NetworkException(curl_strerror($info['result']) ?? 'The stream failed.');
            }
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

            return $code === 200 ? null : new Response($code, $refused);
        } finally {
            curl_multi_remove_handle($multi, $ch);
            curl_multi_close($multi);
        }
    }

    /** @param array<int, mixed> $options */
    private static function configure(\CurlHandle $ch, #[\SensitiveParameter] array $options): void
    {
        try {
            if (!curl_setopt_array($ch, $options)) {
                throw new NetworkException('Could not configure cURL.');
            }
        } catch (\ValueError) {
            // Invalid options are permanent. Do not retry or include credentials in the error.
            throw new ConfigException('Invalid cURL request options.');
        }
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<int, mixed>
     */
    private function options(string $method, string $url, #[\SensitiveParameter] array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }

        return [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
        ];
    }
}
