<?php

declare(strict_types=1);

namespace Foldstream\Tests;

use Foldstream\Client;
use Foldstream\Credentials;
use PHPUnit\Framework\TestCase;

final class ProvisioningTest extends TestCase
{
    public function testRetryRestoreAndManage(): void
    {
        $secret = Client::installationSecret();
        $key = 'fsk_' . str_repeat('a', 43);
        $answer = json_encode(['organization_id' => 42, 'project' => 'p-demo', 'key' => $key]);
        $http = (new FakeTransport())->answer(201, $answer)->answer(201, $answer)
            ->answer(200, '{"url":"https://console.example/invite/code"}')
            ->answer(200, '{"usage":{"events":123}}')
            ->answer(200, '{"pending_plan":"free"}')
            ->answer(200, '{"url":"https://billing.example/session"}');
        for ($i = 0; $i < 2; ++$i) {
            $credentials = Client::provision('fsp_demo', $secret, 'Example', 'admin@example.com', 'version', transport: $http);
        }
        self::assertSame($http->requests[0], $http->requests[1]);
        self::assertSame(Client::DEFAULT_API_URL . '/v1/provision', $http->requests[0]['url']);
        self::assertSame($secret, json_decode($http->requests[0]['body'], true)['installation_secret']);
        $client = Credentials::restore(json_decode(json_encode($credentials->export()), true))->client(transport: $http);
        self::assertSame('https://console.example/invite/code', $client->invitation());
        self::assertSame(123, $client->billing()['usage']['events']);
        self::assertSame('free', $client->choosePlan('free')['pending_plan']);
        self::assertSame('https://billing.example/session', $client->billingPortal());
        foreach (array_slice($http->requests, 2) as $request) {
            self::assertSame('Bearer ' . $key, $request['headers']['Authorization']);
            self::assertStringContainsString('/v1/projects/p-demo/', $request['url']);
        }
        foreach ([$credentials, $client] as $object) {
            self::assertStringNotContainsString($key, print_r($object, true));
            self::assertStringNotContainsString($key, json_encode($object));
            try {
                serialize($object);
                self::fail('Unexpected serialization.');
            } catch (\LogicException $e) {
                self::assertStringNotContainsString($key, $e->getMessage());
            }
        }
    }
}
