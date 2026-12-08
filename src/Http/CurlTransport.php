<?php

declare(strict_types=1);

namespace Foldstream\Http;

use Foldstream\Exception\NetworkException;

/**
 * The transport the client uses unless given another: the curl extension.
 */
final class CurlTransport implements Transport
{
    private const USER_AGENT = 'foldstream-php';

    private ?\CurlHandle $handle = null;

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        // One handle for all plain requests keeps the connection open between them.
        $ch = $this->handle ??= curl_init();
        curl_reset($ch);
        curl_setopt_array($ch, $this->options($method, $url, $headers) + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) max(1, round($timeout * 1000)),
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $answer = curl_exec($ch);
        if (!is_string($answer)) {
            throw new NetworkException(curl_error($ch) ?: 'The request failed.');
        }

        return new Response((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer);
    }

    public function stream(string $url, array $headers, float $idleTimeout): \Generator
    {
        $buffer = '';
        $ch = curl_init();
        curl_setopt_array($ch, $this->options('GET', $url, $headers) + [
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $ch, string $data) use (&$buffer): int {
                $buffer .= $data;

                return strlen($data);
            },
        ]);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $ch);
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

    /**
     * @param array<string, string> $headers
     *
     * @return array<int, mixed>
     */
    private function options(string $method, string $url, array $headers): array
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
