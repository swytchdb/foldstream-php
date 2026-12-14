<?php

declare(strict_types=1);

namespace Foldstream\Tests;

use Foldstream\Exception\ConfigException;
use Foldstream\Http\CurlTransport;
use PHPUnit\Framework\TestCase;

final class CurlTransportTest extends TestCase
{
    public function testInvalidRequestOptionsFailBeforeSending(): void
    {
        $this->expectException(ConfigException::class);
        (new CurlTransport())->send('POST', "https://example.invalid/\0", [], 'private', 1);
    }

    public function testInvalidStreamOptionsAreNotRetryable(): void
    {
        $this->expectException(ConfigException::class);
        (new CurlTransport())->stream("https://example.invalid/\0", [], 1)->rewind();
    }
}
