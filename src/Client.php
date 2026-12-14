<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\ConfigException;
use Foldstream\Exception\FoldstreamException;
use Foldstream\Exception\InvalidException;
use Foldstream\Exception\NetworkException;
use Foldstream\Exception\ServerException;
use Foldstream\Http\CurlTransport;
use Foldstream\Http\Transport;
use Foldstream\Internal\SseParser;
use Foldstream\Internal\Values;

/**
 * Talks to Foldstream on behalf of one project: sends events, manages aggregates and funnels, reads their results
 * and streams them as they change.
 *
 *     $foldstream = new Foldstream\Client(); // FOLDSTREAM_PROJECT and FOLDSTREAM_KEY
 *
 *     $foldstream->track('purchase', ['value' => 49.99, 'shop_id' => 42]);
 *
 *     $revenue = $foldstream->aggregate('revenue', 42)->read();
 *
 * A client holds a backend key, which reads everything in its project: keep it on your server.
 *
 * Every method that talks to Foldstream throws a Foldstream\Exception\FoldstreamException when it fails.
 */
final class Client
{
    public const DEFAULT_API_URL = 'https://api.foldstream.tech';
    public const DEFAULT_COLLECTOR_URL = 'https://events.foldstream.tech';

    /** How many times track() sends an event before giving up. */
    private const TRACK_ATTEMPTS = 3;
    /** Seconds a stream may stay silent before it counts as lost; the server writes at least every 25. */
    private const STREAM_IDLE = 60.0;
    /** Seconds to wait before reconnecting a stream, until the server says otherwise. */
    private const STREAM_RETRY = 3.0;

    /** The project's aggregate definitions. */
    public readonly Aggregates $aggregates;

    /** The project's funnels, funnel templates and their instances. */
    public readonly Funnels $funnels;

    /** The slug of the project the client talks to. */
    public readonly string $project;

    private readonly ?string $key;
    private readonly string $apiUrl;
    private readonly string $collectorUrl;
    private readonly Transport $transport;
    private readonly ?\Closure $onError;

    /**
     * @param string|null    $project       The project's slug. Defaults to the FOLDSTREAM_PROJECT environment
     *                                      variable.
     * @param string|null    $key           A backend key (fsk_…) of that project, from its Settings page in the
     *                                      console. Defaults to the FOLDSTREAM_KEY environment variable. A client
     *                                      with no key can still send events.
     * @param float          $timeout       Seconds a request may take. Streams are not bounded by it.
     * @param float          $maxRetryDelay The longest the client waits, in seconds, before trying again.
     * @param Transport|null $transport     How requests are sent; the curl extension unless given.
     * @param callable|null  $onError       Told, with the exception, about failures no call throws: a stream that
     *                                      lost its connection and is about to reconnect.
     *
     * @throws ConfigException
     */
    public function __construct(
        ?string $project = null,
        #[\SensitiveParameter]
        ?string $key = null,
        string $apiUrl = self::DEFAULT_API_URL,
        string $collectorUrl = self::DEFAULT_COLLECTOR_URL,
        private readonly float $timeout = 30.0,
        private readonly float $maxRetryDelay = 30.0,
        ?Transport $transport = null,
        ?callable $onError = null,
    ) {
        $project ??= self::env('FOLDSTREAM_PROJECT');
        if ($project === null) {
            throw new ConfigException('No project: pass one or set FOLDSTREAM_PROJECT.');
        }
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $project) !== 1) {
            throw new ConfigException(sprintf('"%s" is not a project slug.', $project));
        }
        $this->project = $project;
        $this->key = $key ?? self::env('FOLDSTREAM_KEY');
        $this->apiUrl = rtrim($apiUrl, '/');
        $this->collectorUrl = rtrim($collectorUrl, '/');
        if ($this->apiUrl === '' || $this->collectorUrl === '') {
            throw new ConfigException('The API and collector URLs cannot be empty.');
        }
        $this->transport = $transport ?? new CurlTransport();
        $this->onError = $onError === null ? null : $onError(...);
        $this->aggregates = new Aggregates($this);
        $this->funnels = new Funnels($this);
    }

    /**
     * Sends one event. It needs no backend key.
     *
     * A property's value is a string, a number, a boolean, a date, a backed enum, a Stringable, or a list of
     * those for a property with several values. Everything is sent as text, dates in RFC 3339. Null values are
     * left out. The names "event" and "eid" are reserved. A field used as an aggregate's breakout or a funnel's
     * discriminator must have exactly one value per event.
     *
     * The call returns once the collector has taken the request, retrying a failed delivery twice with the same
     * event ID so that a retry is never a second event. The collector accepts without looking: an event is
     * admitted and processed afterwards, so returning does not mean the event was counted, and a result read
     * straight after may not include it yet.
     *
     * @param array<string, mixed> $properties
     * @param string|null          $id An identity of your choosing, such as "purchase:order-123". Events sent
     *                                 with the same ID within about ten minutes are counted once, however many
     *                                 calls or processes send them. Without it the SDK makes one up.
     *
     * @throws FoldstreamException
     */
    public function track(string $event, array $properties = [], ?string $id = null): void
    {
        if ($event === '') {
            throw new InvalidException('An event needs a name.');
        }
        $query = ['event=' . rawurlencode($event), 'eid=' . rawurlencode($id ?? self::eventId())];
        foreach ($properties as $name => $value) {
            $name = (string) $name;
            if ($name === 'event' || $name === 'eid') {
                throw new InvalidException(sprintf('The property name "%s" is reserved.', $name));
            }
            try {
                $values = Values::list($value);
            } catch (\InvalidArgumentException $e) {
                throw new InvalidException(sprintf('Property "%s": %s.', $name, $e->getMessage()), previous: $e);
            }
            foreach ($values as $text) {
                $query[] = rawurlencode($name) . '=' . rawurlencode($text);
            }
        }
        $url = "{$this->collectorUrl}/{$this->project}/?" . implode('&', $query);

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->transport->send('GET', $url, [], null, $this->timeout);
                if ($response->status >= 200 && $response->status < 300) {
                    return;
                }
                $failure = FoldstreamException::fromResponse($response);
            } catch (NetworkException $e) {
                $failure = $e;
            }
            if ($attempt >= self::TRACK_ATTEMPTS || !$failure->isTemporary()) {
                throw $failure;
            }
            $this->pause(0.2 * 2 ** ($attempt - 1));
        }
    }

    /**
     * Read intervals overlapping [from, to) in Unix milliseconds.
     * @param AggregateRef|string|array<array-key, mixed> $ref
     * @return array{interval:string,points:list<array{start:int,value:int|float}>}
     */
    public function series(AggregateRef|string|array $ref, int $from, int $to, ?string $interval = null): array
    {
        $query = http_build_query(['ids' => (string) AggregateRef::from($ref), 'from' => $from, 'to' => $to, 'interval' => $interval]);

        return $this->request('GET', '/results/series?' . $query);
    }

    /**
     * Reads the current results of the aggregates and funnels a query names.
     *
     *     $results = $foldstream->read(new Query(aggregates: [['revenue', 42]], funnels: ['checkout']));
     *     $results->value('revenue', 42);
     *     $results->funnel('checkout');
     *
     * A combination of breakout values that no event has carried yet reads as 0. Events are processed after they
     * are sent, so a result may not yet include an event tracked a moment ago. The API takes a hundred results a
     * request; this sends as many requests as the query needs.
     *
     * @throws FoldstreamException
     */
    public function read(Query $query): Results
    {
        if ($query->isEmpty()) {
            throw new InvalidException('Name at least one aggregate or funnel.');
        }
        $results = new Results();
        foreach ($query->chunks() as $chunk) {
            $results = $results->with(Results::fromArray(
                $this->request('GET', '/results?' . $chunk->toQueryString()) ?? [],
            ));
        }

        return $results;
    }

    /**
     * Names one aggregate result of the project, to read once or to follow. For an aggregate with a breakout,
     * give one value per breakout field in the order the definition lists them:
     *
     *     $foldstream->aggregate('sold', 42, 'eu')->read();
     */
    public function aggregate(
        string $id,
        string|int|float|bool|\Stringable|\BackedEnum|\DateTimeInterface ...$breakout,
    ): LiveAggregate {
        return new LiveAggregate($this, AggregateRef::of($id, ...$breakout));
    }

    /**
     * Names one funnel of the project, or one instance of a funnel template by the instance's ID, to read once or
     * to follow.
     */
    public function funnel(string $id): LiveFunnel
    {
        return new LiveFunnel($this, $id);
    }

    /**
     * Follows the results a query names. The generator yields their current values once all of them have arrived,
     * and then a new Results each time any of them changes. Every Results is the whole picture at that moment.
     * Foldstream observes results about once a second, so an update is an observation: several events may be
     * behind one change.
     *
     *     foreach ($foldstream->stream($query) as $results) {
     *         $revenue = $results->value('revenue', 42);
     *     }
     *
     * The stream blocks between changes and has no end of its own: break out of the loop to stop it, or pass
     * $timeout to have it end by itself. A lost connection is not an error: the stream reconnects, keeps the
     * values it had, and tells the client's onError. It throws only when asking again cannot help, as with a
     * revoked key or an aggregate the project does not have.
     *
     * A stream follows at most a hundred results. This is for long-running processes such as workers and
     * commands; a web request that needs the numbers once should call read().
     *
     * @param float|null $timeout Seconds after which the stream ends quietly, to within a fraction of a second;
     *                            null for no end.
     *
     * @return \Generator<int, Results, mixed, void>
     *
     * @throws FoldstreamException
     */
    public function stream(Query $query, ?float $timeout = null): \Generator
    {
        if ($query->isEmpty()) {
            throw new InvalidException('Name at least one aggregate or funnel.');
        }
        if ($query->count() > Query::MAX_PER_REQUEST) {
            throw new InvalidException(sprintf('A stream follows at most %d results.', Query::MAX_PER_REQUEST));
        }
        yield from $this->follow($query, $timeout);
    }

    /**
     * Yields recorded combinations on connection, then new and changed rows.
     *
     * @return \Generator<int, array{breakout: list<string>, value: int|float}>
     */
    public function streamBreakouts(string $id, ?float $timeout = null): \Generator
    {
        if ($id === '' || strpbrk($id, ',:') !== false) {
            throw new InvalidException('Invalid aggregate ID.');
        }
        yield from $this->follow(new Query(), $timeout, $id);
    }

    private function follow(Query $query, ?float $timeout, ?string $wide = null): \Generator
    {
        $params = $wide === null ? $query->toQueryString() : 'breakouts=' . rawurlencode($wide);
        $url = $this->projectUrl('/results/stream?' . $params);
        $headers = $this->headers() + ['Accept' => 'text/event-stream', 'Cache-Control' => 'no-store'];
        $deadline = $timeout === null ? null : microtime(true) + $timeout;

        // Nothing is shown until every result asked for has arrived, so that the first Results is a whole picture.
        $pending = [];
        foreach ($query->aggregates as $ref) {
            $pending["a:$ref"] = true;
        }
        foreach ($query->funnels as $id) {
            $pending["f:$id"] = true;
        }
        $aggregates = [];
        $funnels = [];
        $changed = false;
        $retry = self::STREAM_RETRY;
        $failures = 0;

        while (true) {
            $opened = false;
            $failure = null;
            $parser = new SseParser();
            try {
                $body = $this->transport->stream($url, $headers, self::STREAM_IDLE);
                foreach ($body as $chunk) {
                    if ($deadline !== null && microtime(true) >= $deadline) {
                        return;
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    $opened = true;
                    $expired = false;
                    // The server writes the results of one observation together; show them together.
                    foreach ($parser->push($chunk) as [$event, $data]) {
                        $payload = json_decode($data, true);
                        if ($event === 'expired') {
                            $expired = true;
                        } elseif (!is_array($payload) || !is_string($payload['id'] ?? null)) {
                            continue;
                        } elseif ($wide !== null) {
                            if ($event === 'breakout' && $payload['id'] === $wide && is_array($payload['breakout'] ?? null)
                                && (is_int($payload['value'] ?? null) || is_float($payload['value'] ?? null))) {
                                yield ['breakout' => $payload['breakout'], 'value' => $payload['value']];
                            }
                        } elseif ($event === 'aggregate' && (is_int($payload['value'] ?? null) || is_float($payload['value'] ?? null))) {
                            $key = (string) new AggregateRef(
                                $payload['id'],
                                array_map(strval(...), array_values((array) ($payload['breakout'] ?? []))),
                            );
                            $changed = $changed || ($aggregates[$key] ?? null) !== $payload['value'];
                            $aggregates[$key] = $payload['value'];
                            unset($pending["a:$key"]);
                        } elseif ($event === 'funnel' && is_array($payload['completions'] ?? null)) {
                            $completions = array_map(intval(...), array_values($payload['completions']));
                            $changed = $changed || ($funnels[$payload['id']] ?? null) !== $completions;
                            $funnels[$payload['id']] = $completions;
                            unset($pending["f:{$payload['id']}"]);
                        }
                    }
                    if ($changed && $pending === []) {
                        $changed = false;
                        yield new Results($aggregates, $funnels);
                    }
                    if ($expired) {
                        break;
                    }
                }
                $refused = $body->valid() ? null : $body->getReturn();
                if ($refused !== null) {
                    $failure = FoldstreamException::fromResponse($refused);
                    if (!$failure->isTemporary()) {
                        throw $failure;
                    }
                } elseif (!$body->valid()) {
                    $failure = new NetworkException('The stream was cut off.');
                }
                unset($body);
            } catch (NetworkException $e) {
                $failure = $e;
            }
            if ($failure !== null && $this->onError !== null) {
                ($this->onError)($failure);
            }
            if ($opened) {
                $failures = 0;
            }
            $retry = $parser->retry ?? $retry;
            $delay = min($retry * 2 ** min($failures, 6), $this->maxRetryDelay);
            // Spread reconnections out, so that many streams cut off together do not come back together.
            $delay = $delay / 2 + $delay / 2 * (mt_rand() / mt_getrandmax());
            $failures++;
            if ($deadline !== null && microtime(true) + $delay >= $deadline) {
                return;
            }
            $this->pause($delay);
        }
    }

    /**
     * Mints a token for one of your own users' browsers. It reads exactly the aggregates and funnels named, at
     * most a hundred together, until it expires. Nothing is stored for a token: it stays usable until it expires
     * even if the key that minted it is revoked, so keep lifetimes short.
     *
     *     $token = $foldstream->mintToken(aggregates: [['revenue', $shop->id]], funnels: [$funnelId]);
     *     echo json_encode($token); // {"token": …, "expires_at": …}
     *
     * A backend key reads everything in its project. Which results a given user may see is for your application
     * to decide before it calls this.
     *
     * @param list<string> $breakouts Stream every current and future combination of each aggregate ID.
     * @param iterable<AggregateRef|string|array<array-key, mixed>> $aggregates For an aggregate with a breakout,
     *        a reference names one combination: a token for shop 42 cannot read shop 43.
     * @param iterable<string> $funnels   The IDs of funnels, or of instances of funnel templates.
     * @param int|null         $expiresIn The token's lifetime in seconds: 900 (15 minutes) when null, 3600 at
     *                                    most.
     *
     * @throws FoldstreamException
     */
    public function mintToken(
        iterable $aggregates = [],
        iterable $funnels = [],
        ?int $expiresIn = null,
        array $breakouts = [],
    ): Token {
        try {
            $query = new Query($aggregates, $funnels, $breakouts);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidException($e->getMessage(), previous: $e);
        }
        if ($query->isEmpty()) {
            throw new InvalidException('Name at least one aggregate or funnel for the token to read.');
        }
        $body = [];
        foreach ($query->aggregates as $ref) {
            $body['aggregates'][] = ['id' => $ref->id] + ($ref->breakout === [] ? [] : ['breakout' => $ref->breakout]);
        }
        if ($query->funnels !== []) {
            $body['funnels'] = $query->funnels;
        }
        if ($breakouts !== []) {
            $body['breakouts'] = array_values($breakouts);
        }
        if ($expiresIn !== null) {
            $body['expires_in'] = $expiresIn;
        }
        $data = $this->request('POST', '/tokens', $body) ?? [];
        if (!is_string($data['token'] ?? null) || !is_string($data['expires_at'] ?? null)) {
            throw new ServerException('The answer could not be read.');
        }

        return new Token($data['token'], new \DateTimeImmutable($data['expires_at']));
    }

    /**
     * The endpoint a page built with the JavaScript SDK points its tokenUrl at; see TokenEndpoint.
     *
     * @param callable(Query): (Query|bool) $authorize Decides what this request's user may read.
     * @param int|null                      $expiresIn Each token's lifetime in seconds.
     */
    public function tokenEndpoint(callable $authorize, ?int $expiresIn = null, bool $allowBreakouts = false): TokenEndpoint
    {
        return new TokenEndpoint($this, $authorize(...), $expiresIn, $allowBreakouts);
    }

    /**
     * Sends one request to the API under the client's project and returns its decoded JSON answer, or null for an
     * answer with no content.
     *
     * @internal
     *
     * @param array<array-key, mixed>|null $body Sent as JSON.
     *
     * @return array<array-key, mixed>|null
     *
     * @throws FoldstreamException
     */
    public function request(string $method, string $path, ?array $body = null, ?int &$status = null): ?array
    {
        return self::sendJson($this->transport, $this->timeout, $method, $this->projectUrl($path), $this->headers(), $body, $status);
    }

    /** Generate once and persist before sending the activation request. */
    public static function installationSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Call only after explicit acceptance of the supplied document version. */
    public static function provision(
        #[\SensitiveParameter] string $provisioningKey,
        #[\SensitiveParameter] string $installationSecret,
        string $name,
        string $contactEmail,
        string $consentVersion,
        string $apiUrl = self::DEFAULT_API_URL,
        ?Transport $transport = null,
        float $timeout = 30.0,
    ): Credentials {
        if (!str_starts_with($provisioningKey, 'fsp_')) {
            throw new ConfigException('A provisioning key is required.');
        }
        $data = self::sendJson($transport ?? new CurlTransport(), $timeout, 'POST', rtrim($apiUrl, '/') . '/v1/provision',
            ['Authorization' => 'Bearer ' . $provisioningKey], [
                'installation_secret' => $installationSecret,
                'name' => $name,
                'contact_email' => $contactEmail,
                'consent_version' => $consentVersion,
            ]);
        return Credentials::restore([
            'version' => 1,
            'organization_id' => $data['organization_id'] ?? null,
            'project' => $data['project'] ?? null,
            'key' => $data['key'] ?? null,
        ]);
    }

    public function invitation(): string
    {
        return $this->managementUrl('/invite');
    }

    public function billingPortal(?string $returnUrl = null): string
    {
        return $this->managementUrl('/billing/portal', $returnUrl === null ? null : ['return_url' => $returnUrl]);
    }

    private function managementUrl(string $path, ?array $body = null): string
    {
        $url = $this->request('POST', $path, $body)['url'] ?? null;
        if (!is_string($url) || !preg_match('~^https?://~', $url)) {
            throw new ServerException('Missing management URL.');
        }
        return $url;
    }

    /** @return array<string, mixed> */
    public function billing(): array
    {
        return $this->request('GET', '/billing') ?? throw new ServerException('Missing billing data.');
    }

    /** @return array{checkout_url?: string, plan?: string, pending_plan?: string, pending_at?: string} */
    public function choosePlan(string $plan, ?string $currency = null, ?string $successUrl = null, ?string $cancelUrl = null): array
    {
        return $this->request('POST', '/billing/plan', array_filter([
            'plan' => $plan, 'currency' => $currency, 'success_url' => $successUrl, 'cancel_url' => $cancelUrl,
        ], static fn ($value) => $value !== null))
            ?? throw new ServerException('Missing plan decision.');
    }

    public function __serialize(): array
    {
        throw new \LogicException('Persist credentials explicitly instead of serializing a client.');
    }

    public function __debugInfo(): array
    {
        return ['project' => $this->project];
    }

    private static function sendJson(
        Transport $transport, float $timeout, string $method, string $url,
        #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?array $body, ?int &$status = null,
    ): ?array {
        $headers['Accept'] = 'application/json';
        $payload = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            try {
                $payload = json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
            } catch (\JsonException $e) {
                throw new InvalidException('The request cannot be encoded: ' . $e->getMessage(), previous: $e);
            }
        }
        $response = $transport->send($method, $url, $headers, $payload, $timeout);
        $status = $response->status;
        if ($status < 200 || $status > 299) {
            throw FoldstreamException::fromResponse($response);
        }
        if ($response->body === '') {
            return null;
        }
        $data = json_decode($response->body, true);
        if (!is_array($data)) {
            throw new ServerException('The answer could not be read.', $status);
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        if ($this->key === null) {
            throw new ConfigException('No backend key: pass one or set FOLDSTREAM_KEY.');
        }

        return ['Authorization' => 'Bearer ' . $this->key];
    }

    private function projectUrl(string $path): string
    {
        return "{$this->apiUrl}/v1/projects/{$this->project}{$path}";
    }

    private function pause(float $seconds): void
    {
        $seconds = min($seconds, $this->maxRetryDelay);
        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000));
        }
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A random UUID (version 4).
     */
    private static function eventId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
