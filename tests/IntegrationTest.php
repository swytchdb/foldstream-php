<?php

declare(strict_types=1);

namespace Foldstream\Tests;

use Foldstream\Client;
use Foldstream\Exception\ConflictException;
use Foldstream\FunnelStep;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real Foldstream when FOLDSTREAM_INTEGRATION=1. It reads FOLDSTREAM_PROJECT and FOLDSTREAM_KEY,
 * and FOLDSTREAM_API_URL and FOLDSTREAM_COLLECTOR_URL for anything but production (the local stack is
 * http://localhost:18081 and http://localhost:18080). It creates an aggregate and a funnel, which count toward
 * the project's plan, and deletes them when it ends.
 */
final class IntegrationTest extends TestCase
{
    public function testAgainstARealProject(): void
    {
        if (getenv('FOLDSTREAM_INTEGRATION') !== '1') {
            self::markTestSkipped('Set FOLDSTREAM_INTEGRATION=1 to run against a real project.');
        }
        $client = new Client(
            apiUrl: getenv('FOLDSTREAM_API_URL') ?: Client::DEFAULT_API_URL,
            collectorUrl: getenv('FOLDSTREAM_COLLECTOR_URL') ?: Client::DEFAULT_COLLECTOR_URL,
        );
        $event = 'php_sdk_test_' . bin2hex(random_bytes(4));

        $aggregate = $client->aggregates->create(name: 'PHP SDK integration test', event: $event, breakout: ['shop_id']);
        $funnel = null;
        try {
            $funnel = $client->funnels->create(
                name: 'PHP SDK integration test',
                discriminators: ['user_id'],
                steps: [
                    FunnelStep::within('1h', [$aggregate->id, 42]),
                    FunnelStep::within('1h', [$aggregate->id, 43]),
                ],
            );
            try {
                $client->aggregates->delete($aggregate->id);
                self::fail('An aggregate a funnel names was deleted.');
            } catch (ConflictException) {
            }

            self::assertEquals(0, $client->aggregate($aggregate->id, 42)->read());
            $token = $client->mintToken(aggregates: [[$aggregate->id, 42]], funnels: [$funnel->id]);
            self::assertNotSame('', $token->token);

            $client->track($event, ['shop_id' => 42, 'user_id' => 'u1']);
            $counted = null;
            foreach ($client->aggregate($aggregate->id, 42)->stream(timeout: 60.0) as $value) {
                if ($value == 1) {
                    $counted = $value;
                    break;
                }
            }
            self::assertEquals(1, $counted, 'The stream ended before the event was counted.');
            self::assertCount(2, $client->funnel($funnel->id)->read());
        } finally {
            // The funnel goes before the aggregate it names.
            if ($funnel !== null) {
                $client->funnels->delete($funnel->id);
            }
            $client->aggregates->delete($aggregate->id);
        }
    }
}
