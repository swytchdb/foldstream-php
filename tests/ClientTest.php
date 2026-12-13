<?php

declare(strict_types=1);

namespace Foldstream\Tests;

use Foldstream\Aggregate;
use Foldstream\AggregateMethod;
use Foldstream\AggregateRef;
use Foldstream\Client;
use Foldstream\Exception\BadRequestException;
use Foldstream\Exception\ConfigException;
use Foldstream\Exception\ConflictException;
use Foldstream\Exception\ErrorCode;
use Foldstream\Exception\ForbiddenException;
use Foldstream\Exception\FoldstreamException;
use Foldstream\Exception\InvalidException;
use Foldstream\Exception\NetworkException;
use Foldstream\Exception\NotFoundException;
use Foldstream\Exception\ServerException;
use Foldstream\Exception\UnauthorizedException;
use Foldstream\FieldType;
use Foldstream\FunnelStep;
use Foldstream\Http\Response;
use Foldstream\Query;
use Foldstream\Results;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

enum Region: string
{
    case Europe = 'eu';
}

final class ClientTest extends TestCase
{
    private const API = 'https://api.test/v1/projects/my-shop';

    private FakeTransport $transport;

    /** @var list<FoldstreamException> */
    private array $reported = [];

    public function testBreakouts(): void
    {
        $this->transport->answer(200, '{"rows":[],"cursor":"9007199254740993"}');
        $this->transport->answer(200, '{"rows":[{"breakout":["42","a:b,c"],"value":12.5}],"cursor":"0"}');
        $aggregates = $this->client()->aggregates;
        $first = $aggregates->breakouts('sold');
        $last = $aggregates->breakouts('sold', $first['cursor']);
        $url = self::API . '/aggregates/sold/breakouts';
        self::assertSame($url, $this->transport->requests[0]['url']);
        self::assertSame($url . '?cursor=9007199254740993', $this->transport->requests[1]['url']);
        self::assertSame([['breakout' => ['42', 'a:b,c'], 'value' => 12.5]], $last['rows']);
        self::assertSame('0', $last['cursor']);
    }

    public function testSeries(): void
    {
        $this->transport->answer(200, '{"interval":"5s","points":[{"start":0,"value":7}]}');
        $series = $this->client()->series(['sold', 'x:y'], 1000, 6000, '5s');
        self::assertSame(7, $series['points'][0]['value']);
        self::assertSame(self::API . '/results/series?ids=sold%3Ax%253Ay&from=1000&to=6000&interval=5s', $this->transport->requests[0]['url']);
    }

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->reported = [];
    }

    private function client(?string $key = 'fsk_test'): Client
    {
        return new Client(
            project: 'my-shop',
            key: $key,
            apiUrl: 'https://api.test/',
            collectorUrl: 'https://events.test',
            maxRetryDelay: 0.0,
            transport: $this->transport,
            onError: function (FoldstreamException $e): void {
                $this->reported[] = $e;
            },
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private static function query(string $url): array
    {
        $out = [];
        foreach (explode('&', (string) parse_url($url, \PHP_URL_QUERY)) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $out[rawurldecode($name)][] = rawurldecode($value);
        }

        return $out;
    }

    public function testConfiguration(): void
    {
        putenv('FOLDSTREAM_PROJECT');
        putenv('FOLDSTREAM_KEY');
        unset($_SERVER['FOLDSTREAM_PROJECT'], $_SERVER['FOLDSTREAM_KEY'], $_ENV['FOLDSTREAM_PROJECT'], $_ENV['FOLDSTREAM_KEY']);
        try {
            new Client(transport: $this->transport);
            self::fail('A client without a project was made.');
        } catch (ConfigException $e) {
            self::assertSame(ErrorCode::Config, $e->errorCode());
        }
        try {
            new Client(project: 'Not A Slug');
            self::fail('A client with a bad slug was made.');
        } catch (ConfigException) {
        }

        putenv('FOLDSTREAM_PROJECT=from-env');
        putenv('FOLDSTREAM_KEY=fsk_env');
        try {
            $client = new Client(apiUrl: 'https://api.test', transport: $this->transport);
            self::assertSame('from-env', $client->project);
            $this->transport->answer(200, '[]');
            $client->aggregates->list();
            self::assertSame('https://api.test/v1/projects/from-env/aggregates', $this->transport->requests[0]['url']);
            self::assertSame('Bearer fsk_env', $this->transport->requests[0]['headers']['Authorization']);
        } finally {
            putenv('FOLDSTREAM_PROJECT');
            putenv('FOLDSTREAM_KEY');
        }
    }

    public function testACallThatNeedsAKeyWithoutOne(): void
    {
        putenv('FOLDSTREAM_KEY');
        unset($_SERVER['FOLDSTREAM_KEY'], $_ENV['FOLDSTREAM_KEY']);
        $client = $this->client(key: null);
        $this->transport->answer(204);
        $client->track('signup');
        self::assertCount(1, $this->transport->requests);

        $this->expectException(ConfigException::class);
        $client->aggregates->list();
    }

    public function testTrack(): void
    {
        $this->transport->answer(204);
        $this->client()->track('purchase', [
            'order_id' => 'order 123',
            'value' => 49.99,
            'big' => 1.0e21,
            'whole' => 3.0,
            'shop_id' => 42,
            'gift' => true,
            'at' => new \DateTimeImmutable('2026-12-08T10:30:00.250+01:00'),
            'region' => Region::Europe,
            'tags' => ['a', 'b'],
            'sizes' => [1, 'L', null],
            'none' => null,
        ], id: 'purchase:order-123');

        $request = $this->transport->requests[0];
        self::assertSame('GET', $request['method']);
        self::assertStringStartsWith('https://events.test/my-shop/?', $request['url']);
        self::assertArrayNotHasKey('Authorization', $request['headers']);
        self::assertSame([
            'event' => ['purchase'],
            'eid' => ['purchase:order-123'],
            'order_id' => ['order 123'],
            'value' => ['49.99'],
            'big' => ['1000000000000000000000'],
            'whole' => ['3'],
            'shop_id' => ['42'],
            'gift' => ['true'],
            'at' => ['2026-12-08T09:30:00.250Z'],
            'region' => ['eu'],
            'tags' => ['a', 'b'],
            'sizes' => ['1', 'L'],
        ], self::query($request['url']));
    }

    public function testTrackRefusesBadInput(): void
    {
        $client = $this->client();
        foreach ([
            fn () => $client->track(''),
            fn () => $client->track('x', ['eid' => '1']),
            fn () => $client->track('x', ['m' => new \stdClass()]),
            fn () => $client->track('x', ['m' => [['nested']]]),
        ] as $call) {
            try {
                $call();
                self::fail('A bad event was sent.');
            } catch (InvalidException $e) {
                self::assertSame(0, $e->status);
            }
        }
        self::assertSame([], $this->transport->requests);
    }

    public function testTrackRetriesWithTheSameId(): void
    {
        $this->transport->answer(502)->fail(new NetworkException('reset'))->answer(204);
        $this->client()->track('signup');

        $ids = array_map(static fn (array $r): string => self::query($r['url'])['eid'][0], $this->transport->requests);
        self::assertCount(3, $ids);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ids[0]);
        self::assertSame([$ids[0], $ids[0], $ids[0]], $ids);
    }

    public function testTrackGivesUp(): void
    {
        $this->transport->answer(503)->answer(503)->answer(503);
        try {
            $this->client()->track('signup');
            self::fail('A failing collector went unnoticed.');
        } catch (ServerException $e) {
            self::assertSame(503, $e->status);
        }
        self::assertCount(3, $this->transport->requests);

        $this->transport->answer(405);
        try {
            $this->client()->track('signup');
            self::fail('A refusal went unnoticed.');
        } catch (BadRequestException) {
        }
        self::assertCount(4, $this->transport->requests);
    }

    public function testAggregateRef(): void
    {
        $ref = AggregateRef::of('sold', 42, 'a b:c,d~', true, Region::Europe);
        self::assertSame('sold:42:a+b%3Ac%2Cd~:true:eu', (string) $ref);
        self::assertEquals($ref, AggregateRef::parse((string) $ref));
        self::assertEquals($ref, AggregateRef::from(['sold', 42, 'a b:c,d~', true, Region::Europe]));
        self::assertEquals(new AggregateRef('a'), AggregateRef::from('a'));
        self::assertSame(['', ''], AggregateRef::of('views', '', '')->breakout);

        $this->expectException(\InvalidArgumentException::class);
        new AggregateRef('a:b');
    }

    public function testRead(): void
    {
        // The server spells a space as "+"; a value read back must be found however the client escapes.
        $this->transport->answer(200, '{"aggregates":{"a":7,"sold:42:big+shop":3.5},"funnels":{"f1":[120,45,9]}}');
        $results = $this->client()->read(new Query(
            aggregates: ['a', ['sold', 42, 'big shop'], AggregateRef::of('a')],
            funnels: ['f1', 'f1'],
        ));

        $request = $this->transport->requests[0];
        self::assertSame('GET', $request['method']);
        self::assertStringStartsWith(self::API . '/results?', $request['url']);
        self::assertSame('Bearer fsk_test', $request['headers']['Authorization']);
        self::assertSame(['ids' => ['a,sold:42:big+shop'], 'funnels' => ['f1']], self::query($request['url']));

        self::assertSame(7, $results->value('a'));
        self::assertSame(3.5, $results->value('sold', 42, 'big shop'));
        self::assertSame(3.5, $results->value(AggregateRef::of('sold', 42, 'big shop')));
        self::assertNull($results->value('sold', 43, 'big shop'));
        self::assertSame([120, 45, 9], $results->funnel('f1'));
        self::assertNull($results->funnel('f2'));
        self::assertSame(
            '{"aggregates":{"a":7,"sold:42:big+shop":3.5},"funnels":{"f1":[120,45,9]}}',
            json_encode($results),
        );
        self::assertSame('{"aggregates":{},"funnels":{}}', json_encode(new Results()));
    }

    public function testReadSplitsLargeQueries(): void
    {
        $this->transport
            ->answer(200, '{"aggregates":{"sold:0":1},"funnels":{}}')
            ->answer(200, '{"aggregates":{"sold:149":2},"funnels":{"f2":[1]}}');
        $results = $this->client()->read(new Query(
            aggregates: array_map(static fn (int $i): array => ['sold', $i], range(0, 149)),
            funnels: ['f1', 'f2'],
        ));

        self::assertCount(2, $this->transport->requests);
        $first = self::query($this->transport->requests[0]['url']);
        $second = self::query($this->transport->requests[1]['url']);
        self::assertCount(100, explode(',', $first['ids'][0]));
        self::assertArrayNotHasKey('funnels', $first);
        self::assertCount(50, explode(',', $second['ids'][0]));
        self::assertSame(['f1,f2'], $second['funnels']);
        self::assertSame(1, $results->value('sold', 0));
        self::assertSame(2, $results->value('sold', 149));
        self::assertSame([1], $results->funnel('f2'));

        $this->expectException(InvalidException::class);
        $this->client()->read(new Query());
    }

    public function testLiveResults(): void
    {
        $this->transport
            ->answer(200, '{"aggregates":{"sold:42":12},"funnels":{}}')
            ->answer(200, '{"aggregates":{},"funnels":{"f1":[3,1]}}');
        self::assertSame(12, $this->client()->aggregate('sold', 42)->read());
        self::assertSame([3, 1], $this->client()->funnel('f1')->read());
        self::assertSame(['ids' => ['sold:42']], self::query($this->transport->requests[0]['url']));
        self::assertSame(['funnels' => ['f1']], self::query($this->transport->requests[1]['url']));
    }

    /**
     * @return iterable<string, array{int, class-string<FoldstreamException>, ErrorCode}>
     */
    public static function statuses(): iterable
    {
        yield '400' => [400, BadRequestException::class, ErrorCode::BadRequest];
        yield '401' => [401, UnauthorizedException::class, ErrorCode::Unauthorized];
        yield '403' => [403, ForbiddenException::class, ErrorCode::Forbidden];
        yield '404' => [404, NotFoundException::class, ErrorCode::NotFound];
        yield '409' => [409, ConflictException::class, ErrorCode::Conflict];
        yield '422' => [422, InvalidException::class, ErrorCode::Invalid];
        yield '500' => [500, ServerException::class, ErrorCode::Server];
        yield '503' => [503, ServerException::class, ErrorCode::Server];
    }

    /**
     * @param class-string<FoldstreamException> $class
     */
    #[DataProvider('statuses')]
    public function testErrors(int $status, string $class, ErrorCode $code): void
    {
        $this->transport->answer($status, '{"error":"nope","fields":{"ids":"This project has no aggregate \"x\"."}}');
        try {
            $this->client()->aggregate('x')->read();
            self::fail('A refusal went unnoticed.');
        } catch (FoldstreamException $e) {
            self::assertInstanceOf($class, $e);
            self::assertSame($code, $e->errorCode());
            self::assertSame($status, $e->status);
            self::assertSame('nope', $e->getMessage());
            self::assertSame(['ids' => 'This project has no aggregate "x".'], $e->fields);
        }
    }

    public function testErrorsWithoutAReadableBody(): void
    {
        $this->transport->answer(502, '<html>Bad Gateway</html>')->fail(new NetworkException('timed out'));
        try {
            $this->client()->funnel('f')->read();
            self::fail('A refusal went unnoticed.');
        } catch (ServerException $e) {
            self::assertSame('The API answered 502.', $e->getMessage());
        }
        try {
            $this->client()->funnel('f')->read();
            self::fail('A failure went unnoticed.');
        } catch (NetworkException $e) {
            self::assertSame(ErrorCode::Network, $e->errorCode());
            self::assertSame(0, $e->status);
            self::assertTrue($e->isTemporary());
        }
    }

    public function testAggregates(): void
    {
        $aggregate = '{"id":"rev","name":"Revenue by shop","event":"purchase","field":"value","type":"decimal",'
            . '"method":"sum","breakout":["shop_id"],"expression":"sum(purchase.value) by shop_id","backfilling":true,'
            . '"combinations":3,"created_at":"2026-12-08T01:02:03Z","created_by":0}';
        $plain = '{"id":"p","name":"Purchases","event":"purchase","method":"count","expression":"count(purchase)",'
            . '"backfilling":false,"created_at":"2026-12-08T01:02:03Z","created_by":7}';
        $this->transport->answer(200, "[$aggregate,$plain]")->answer(201, $plain)->answer(201, $aggregate)->answer(204);
        $client = $this->client();

        [$first, $second] = $client->aggregates->list();
        self::assertInstanceOf(Aggregate::class, $first);
        self::assertSame('rev', $first->id);
        self::assertSame(AggregateMethod::Sum, $first->method);
        self::assertSame(FieldType::Decimal, $first->type);
        self::assertSame('value', $first->field);
        self::assertSame(['shop_id'], $first->breakout);
        self::assertTrue($first->backfilling);
        self::assertSame(3, $first->combinations);
        self::assertSame('2026-12-08T01:02:03+00:00', $first->createdAt->format(\DATE_ATOM));
        self::assertNull($second->field);
        self::assertNull($second->type);
        self::assertSame([], $second->breakout);
        self::assertNull($second->combinations);
        self::assertSame(7, $second->createdBy);

        $client->aggregates->create(name: 'Purchases', event: 'purchase');
        self::assertSame('POST', $this->transport->requests[1]['method']);
        self::assertSame(self::API . '/aggregates', $this->transport->requests[1]['url']);
        self::assertSame('application/json', $this->transport->requests[1]['headers']['Content-Type']);
        self::assertSame(['name' => 'Purchases', 'event' => 'purchase', 'method' => 'count'], $this->transport->json(1));

        $client->aggregates->create(
            name: 'Revenue by shop',
            event: 'purchase',
            field: 'value',
            type: FieldType::Decimal,
            method: AggregateMethod::Sum,
            breakout: ['shop_id'],
        );
        self::assertSame([
            'name' => 'Revenue by shop', 'event' => 'purchase', 'method' => 'sum', 'field' => 'value',
            'type' => 'decimal', 'breakout' => ['shop_id'],
        ], $this->transport->json(2));

        $client->aggregates->delete('a/b');
        self::assertSame('DELETE', $this->transport->requests[3]['method']);
        self::assertSame(self::API . '/aggregates/a%2Fb', $this->transport->requests[3]['url']);
    }

    public function testFunnels(): void
    {
        $funnel = '{"id":"f1","name":"Shop conversion","discriminators":["user_id"],"parameters":["shop_id"],'
            . '"steps":[{"results":[{"aggregate":"views","breakout":[""]}],"window_seconds":3600},'
            . '{"results":[{"aggregate":"purchases","breakout":[""]},{"aggregate":"refunds"}],"window_seconds":604800}],'
            . '"completions":[0,0],"instances":[{"id":"f1.abc","template":"f1","arguments":["42"],"completions":[5,2],'
            . '"created_at":"2026-12-08T01:02:03Z"}],"created_at":"2026-12-08T01:02:03Z","created_by":7}';
        $instance = '{"id":"f1.abc","template":"f1","arguments":["42"],"created_at":"2026-12-08T01:02:03Z"}';
        $this->transport
            ->answer(200, "[$funnel]")
            ->answer(201, $funnel)
            ->answer(201, $instance)
            ->answer(200, $instance)
            ->answer(204)
            ->answer(404, '{"error":"no such funnel"}');
        $client = $this->client();

        [$listed] = $client->funnels->list();
        self::assertTrue($listed->isTemplate());
        self::assertSame(['shop_id'], $listed->parameters);
        self::assertEquals([
            new FunnelStep([new AggregateRef('views', [''])], 3600),
            new FunnelStep([new AggregateRef('purchases', ['']), new AggregateRef('refunds')], 604800),
        ], $listed->steps);
        self::assertSame([5, 2], $listed->instances[0]->completions);
        self::assertNull($listed->instances[0]->created);
        self::assertSame(7, $listed->createdBy);

        $client->funnels->create(
            name: 'Shop conversion',
            discriminators: ['user_id'],
            parameters: ['shop_id'],
            steps: [
                FunnelStep::within('1h', ['views', '']),
                FunnelStep::within(new \DateInterval('P7D'), AggregateRef::of('purchases', ''), 'refunds'),
            ],
        );
        self::assertSame(self::API . '/funnels', $this->transport->requests[1]['url']);
        self::assertSame([
            'name' => 'Shop conversion',
            'discriminators' => ['user_id'],
            'parameters' => ['shop_id'],
            'steps' => [
                ['results' => [['aggregate' => 'views', 'breakout' => ['']]], 'window_seconds' => 3600],
                [
                    'results' => [['aggregate' => 'purchases', 'breakout' => ['']], ['aggregate' => 'refunds']],
                    'window_seconds' => 604800,
                ],
            ],
        ], $this->transport->json(1));

        $made = $client->funnels->instantiate('f1', ['shop_id' => 42]);
        self::assertSame('f1.abc', $made->id);
        self::assertSame('f1', $made->template);
        self::assertSame(['42'], $made->arguments);
        self::assertTrue($made->created);
        self::assertSame(self::API . '/funnels/f1/instances', $this->transport->requests[2]['url']);
        self::assertSame(['values' => ['shop_id' => '42']], $this->transport->json(2));
        self::assertFalse($client->funnels->instantiate('f1', ['shop_id' => 42])->created);

        $client->funnels->delete('f1.abc');
        self::assertSame(self::API . '/funnels/f1.abc', $this->transport->requests[4]['url']);

        $this->expectException(NotFoundException::class);
        $client->funnels->delete('gone');
    }

    public function testFunnelStepWindows(): void
    {
        self::assertSame(90, FunnelStep::within(90, 'a')->windowSeconds);
        self::assertSame(90, FunnelStep::within('90s', 'a')->windowSeconds);
        self::assertSame(1800, FunnelStep::within('30m', 'a')->windowSeconds);
        self::assertSame(43200, FunnelStep::within('12h', 'a')->windowSeconds);
        self::assertSame(604800, FunnelStep::within('7d', 'a')->windowSeconds);
        self::assertSame(5400, FunnelStep::within(new \DateInterval('PT1H30M'), 'a')->windowSeconds);

        foreach ([fn () => FunnelStep::within('soon', 'a'), fn () => FunnelStep::within('29d', 'a'), fn () => FunnelStep::within(0, 'a'), fn () => FunnelStep::within('1h')] as $bad) {
            try {
                $bad();
                self::fail('A bad step was made.');
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testMintToken(): void
    {
        $this->transport->answer(201, '{"token":"jwt","expires_at":"2026-12-08T01:17:03Z"}');
        $token = $this->client()->mintToken(aggregates: ['a', ['sold', 42, 7]], funnels: ['f1'], expiresIn: 600);

        self::assertSame(self::API . '/tokens', $this->transport->requests[0]['url']);
        self::assertSame([
            'aggregates' => [['id' => 'a'], ['id' => 'sold', 'breakout' => ['42', '7']]],
            'funnels' => ['f1'],
            'expires_in' => 600,
        ], $this->transport->json(0));
        self::assertSame('jwt', $token->token);
        self::assertSame('2026-12-08T01:17:03+00:00', $token->expiresAt->format(\DATE_ATOM));
        self::assertSame('{"token":"jwt","expires_at":"2026-12-08T01:17:03.000+00:00"}', json_encode($token));

        $this->expectException(InvalidException::class);
        $this->client()->mintToken();
    }

    public function testTokenEndpoint(): void
    {
        $requested = null;
        $decision = new Query(aggregates: [['sold', 42]]);
        $endpoint = $this->client()->tokenEndpoint(function (Query $query) use (&$requested, &$decision) {
            $requested = $query;

            return $decision;
        }, expiresIn: 300);

        $this->transport->answer(201, '{"token":"jwt","expires_at":"2026-12-08T01:17:03Z"}');
        $response = $endpoint->handle('POST', '{"aggregates":["a","sold:43",{"id":"sold","breakout":["44"]}],"funnels":["f1"]}');
        self::assertSame(200, $response->status);
        self::assertSame('application/json', $response->headers['Content-Type']);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertSame('jwt', json_decode($response->body, true)['token']);
        self::assertEquals(new Query(
            aggregates: [new AggregateRef('a'), new AggregateRef('sold', ['43']), new AggregateRef('sold', ['44'])],
            funnels: ['f1'],
        ), $requested);
        // Whatever the page asked for, the token is for what the application decided.
        self::assertSame(
            ['aggregates' => [['id' => 'sold', 'breakout' => ['42']]], 'expires_in' => 300],
            $this->transport->json(0),
        );

        $decision = true;
        $this->transport->answer(201, '{"token":"jwt","expires_at":"2026-12-08T01:17:03Z"}');
        self::assertSame(200, $endpoint->handle('post', '{"funnels":["f1"]}')->status);
        self::assertSame(['funnels' => ['f1'], 'expires_in' => 300], $this->transport->json(1));

        $decision = false;
        self::assertSame(403, $endpoint->handle('POST', '{"funnels":["f1"]}')->status);
        self::assertCount(2, $this->transport->requests);

        self::assertSame(400, $endpoint->handle('POST', 'not json')->status);
        self::assertSame(400, $endpoint->handle('POST', '{"aggregates":[{"breakout":["1"]}]}')->status);
        $refused = $endpoint->handle('GET', '');
        self::assertSame(405, $refused->status);
        self::assertSame('POST', $refused->headers['Allow']);

        $decision = true;
        $this->transport->answer(422, '{"error":"invalid input","fields":{"funnels":"This project has no funnel \"f9\"."}}');
        $response = $endpoint->handle('POST', '{"funnels":["f9"]}');
        self::assertSame(422, $response->status);
        self::assertStringContainsString('no funnel', $response->body);

        $this->transport->answer(500, '{"error":"boom"}');
        $response = $endpoint->handle('POST', '{"funnels":["f1"]}', $failure);
        self::assertSame(502, $response->status);
        self::assertInstanceOf(ServerException::class, $failure);
        self::assertStringNotContainsString('boom', $response->body);
    }

    public function testStreamBreakouts(): void
    {
        $this->transport->connection(static function (): \Generator {
            yield "event: breakout\ndata: {\"id\":\"sold\",\"breakout\":[\"42\",\"7\"],\"value\":0}\n\n";
            yield "event: breakout\ndata: {\"id\":\"sold\",\"breakout\":[\"43\",\"7\"],\"value\":2.5}\n\n";
        });
        $seen = [];
        foreach ($this->client()->streamBreakouts('sold', 2) as $row) {
            $seen[] = $row;
            if (count($seen) === 2) {
                break;
            }
        }
        self::assertSame(self::API . '/results/stream?breakouts=sold', $this->transport->streams[0]['url']);
        self::assertSame([['breakout' => ['42', '7'], 'value' => 0], ['breakout' => ['43', '7'], 'value' => 2.5]], $seen);
    }

    public function testBreakoutTokenHandler(): void
    {
        $client = $this->client();
        $body = '{"breakouts":["sold"]}';
        $authorize = static fn (Query $scope): bool => $scope->breakouts === ['sold'];
        self::assertSame(403, $client->tokenEndpoint($authorize)->handle('POST', $body)->status);
        $this->transport->answer(201, '{"token":"abc","expires_at":"2030-01-01T00:00:00Z"}');
        self::assertSame(200, $client->tokenEndpoint($authorize, allowBreakouts: true)->handle('POST', $body)->status);
        self::assertSame($body, $this->transport->requests[0]['body']);
    }

    public function testStream(): void
    {
        $this->transport
            ->connection(static function (): \Generator {
                yield '';
                // One observation arrives in pieces that split an event in two.
                yield "retry: 1\n\nevent: aggregate\ndata: {\"id\":\"a\",\"value\":7}\n\nevent: aggre";
                yield "gate\ndata: {\"id\":\"sold\",\"breakout\":[\"42\",\"big shop\"],\"value\":3}\n\n";
                yield "event: funnel\r\ndata: {\"id\":\"f1\",\"completions\":[120,45,9]}\r\n\r\n";
                yield '';
                yield ": keepalive\n\nevent: unknown\ndata: {}\n\nevent: funnel\ndata: {\"id\":\"f1\",\"completions\":[121,45,9]}\n\n";
                // The same value again is not news.
                yield "event: aggregate\ndata: {\"id\":\"a\",\"value\":7}\n\n";

                return null; // the server went away
            })
            ->connection(static function (): \Generator {
                throw new NetworkException('connection refused');
                yield '';
            })
            ->connection(static function (): \Generator {
                yield from [];

                return new Response(503, '{"error":"starting"}');
            })
            ->connection(static function (): \Generator {
                // A new connection sends everything again; only what differs is shown.
                yield "event: aggregate\ndata: {\"id\":\"a\",\"value\":8}\n\n"
                    . "event: aggregate\ndata: {\"id\":\"sold\",\"breakout\":[\"42\",\"big shop\"],\"value\":3}\n\n"
                    . "event: funnel\ndata: {\"id\":\"f1\",\"completions\":[121,45,9]}\n\n";
                yield "event: expired\ndata: {}\n\n";
                self::fail('The stream kept reading after it expired.');
            })
            ->connection(static function (): \Generator {
                yield "event: aggregate\ndata: {\"id\":\"a\",\"value\":9}\n\n";

                return new Response(200);
            });

        $query = new Query(aggregates: ['a', ['sold', 42, 'big shop']], funnels: ['f1']);
        $seen = [];
        foreach ($this->client()->stream($query) as $results) {
            $seen[] = [$results->value('a'), $results->value('sold', 42, 'big shop'), $results->funnel('f1')];
            if (count($seen) === 4) {
                break;
            }
        }

        self::assertSame([
            [7, 3, [120, 45, 9]],
            [7, 3, [121, 45, 9]],
            [8, 3, [121, 45, 9]],
            [9, 3, [121, 45, 9]],
        ], $seen);
        self::assertCount(5, $this->transport->streams);
        $stream = $this->transport->streams[0];
        self::assertStringStartsWith(self::API . '/results/stream?', $stream['url']);
        self::assertSame(['ids' => ['a,sold:42:big+shop'], 'funnels' => ['f1']], self::query($stream['url']));
        self::assertSame('Bearer fsk_test', $stream['headers']['Authorization']);
        self::assertSame('text/event-stream', $stream['headers']['Accept']);
        // Cut off, refused to connect, and answered 503; an expired stream is no failure.
        self::assertCount(3, $this->reported);
        self::assertInstanceOf(NetworkException::class, $this->reported[0]);
        self::assertInstanceOf(NetworkException::class, $this->reported[1]);
        self::assertInstanceOf(ServerException::class, $this->reported[2]);
    }

    public function testStreamOfOneResult(): void
    {
        $closed = false;
        $this->transport->connection(static function () use (&$closed): \Generator {
            try {
                yield "event: aggregate\ndata: {\"id\":\"sold\",\"breakout\":[\"42\"],\"value\":1.5}\n\n";
                yield "event: aggregate\ndata: {\"id\":\"sold\",\"breakout\":[\"42\"],\"value\":2}\n\n";
                yield '';
            } finally {
                $closed = true;
            }
        })->connection(static function (): \Generator {
            yield "event: funnel\ndata: {\"id\":\"f1\",\"completions\":[1,0]}\n\n";
        });

        $values = [];
        foreach ($this->client()->aggregate('sold', 42)->stream() as $value) {
            $values[] = $value;
            if (count($values) === 2) {
                break;
            }
        }
        self::assertSame([1.5, 2], $values);
        self::assertTrue($closed, 'The connection stayed open after the loop ended.');

        foreach ($this->client()->funnel('f1')->stream() as $completions) {
            self::assertSame([1, 0], $completions);
            break;
        }
    }

    public function testStreamEndsOnAnErrorThatWillNotPass(): void
    {
        $this->transport->connection(static function (): \Generator {
            yield from [];

            return new Response(422, '{"error":"invalid input","fields":{"funnels":"This project has no funnel \"nope\"."}}');
        });
        try {
            foreach ($this->client()->funnel('nope')->stream() as $completions) {
                self::fail('A stream of nothing yielded.');
            }
            self::fail('The stream ended without saying why.');
        } catch (InvalidException $e) {
            self::assertArrayHasKey('funnels', $e->fields);
        }
        self::assertCount(1, $this->transport->streams);
        self::assertSame([], $this->reported);
    }

    public function testStreamEndsAfterItsTimeout(): void
    {
        $this->transport->connection(static function (): \Generator {
            yield "event: aggregate\ndata: {\"id\":\"a\",\"value\":1}\n\n";
            while (true) {
                usleep(1000);
                yield '';
            }
        });
        $values = [];
        $started = microtime(true);
        foreach ($this->client()->aggregate('a')->stream(timeout: 0.05) as $value) {
            $values[] = $value;
        }
        self::assertSame([1], $values);
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    public function testStreamRefusesWhatItCannotFollow(): void
    {
        $client = $this->client();
        try {
            foreach ($client->stream(new Query()) as $results) {
            }
            self::fail('A stream of nothing started.');
        } catch (InvalidException) {
        }
        $this->expectException(InvalidException::class);
        foreach ($client->stream(new Query(aggregates: array_map(static fn (int $i): array => ['sold', $i], range(0, 100)))) as $results) {
        }
    }
}
