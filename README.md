# Foldstream PHP SDK

Build real-time analytics into your applications. Foldstream collects events, computes aggregates and conversion
funnels, and delivers live results to your application.

The PHP SDK sends events from your server, manages aggregates and funnels, reads their results, and streams those
results as they change. It also issues the scoped tokens a browser needs to read results directly.

## Installation

```sh
composer require foldstream/sdk
```

The SDK requires PHP 8.2 or later with the `curl` and `json` extensions. It has no other dependencies.

## Quickstart

Create a project in the [Foldstream console](https://console.foldstream.tech) and obtain its slug and a backend key from
project settings.

```sh
export FOLDSTREAM_PROJECT=my-shop
export FOLDSTREAM_KEY=your-backend-key
```

Create a client, define an aggregate that counts purchases, and send an event:

```php
use Foldstream\Client;

$foldstream = new Client();

$purchases = $foldstream->aggregates->create(name: 'Purchases', event: 'purchase');

echo 'Aggregate ID: ', $purchases->id, "\n";

$foldstream->track('purchase', [
    'order_id' => 'order-123',
    'value' => 49.99,
    'currency' => 'EUR',
]);
```

Save the aggregate ID in your application configuration. Create definitions during setup rather than on every request.

Read the aggregate's current value:

```php
$count = $foldstream->aggregate($purchases->id)->read();
```

Events are processed asynchronously. A value read straight after sending an event may not include it yet.

## The client

`new Client()` reads `FOLDSTREAM_PROJECT` and `FOLDSTREAM_KEY`. Named arguments override them:

```php
$foldstream = new Client(project: 'my-shop', key: $secrets->get('foldstream'));
```

| Argument                 | Purpose                                                                 |
|--------------------------|-------------------------------------------------------------------------|
| `project`                | The project's slug                                                      |
| `key`                    | A backend key of that project                                           |
| `timeout`                | Seconds a request may take; 30 by default                               |
| `maxRetryDelay`          | The longest the client waits before trying again; 30 seconds by default |
| `apiUrl`, `collectorUrl` | Other hosts, such as a local stack                                      |
| `transport`              | A `Foldstream\Http\Transport` to send requests with, in place of curl   |
| `onError`                | A callable told about failures no call throws                           |

A backend key authorizes access to every result and definition in its project: keep it on your server.

## Collecting events

```php
$foldstream->track('page_view', ['path' => '/pricing']);
```

An event consists of a name and optional properties. A property value is a string, a number, a boolean, a
`DateTimeInterface`, a backed enum, a `Stringable`, or a list of those. Values are transmitted as text; dates use
RFC 3339. Null values are omitted. The property names `event` and `eid` are reserved.

Fields used as aggregate breakouts or funnel discriminators must have exactly one value per event.

### Event identity and delivery

The SDK generates an event ID and reuses it when retrying delivery. To identify a business event across separate calls
or processes, supply your own stable ID:

```php
$foldstream->track(
    'purchase',
    ['order_id' => 'order-123', 'value' => 49.99, 'shop_id' => 42],
    id: 'purchase:order-123',
);
```

Repeated submissions of the same event ID within the approximately ten-minute deduplication window are counted once.

`track()` blocks until the collector has taken the request, retrying transient failures up to twice, and throws if
delivery fails. Returning indicates that the request was accepted, not that the event was admitted or processed: an
event for an unknown project, or for a project that has used its plan's events, is dropped later without an error.

To keep delivery out of a response's way, send events from a queue worker or after the response has been sent. The SDK
does not queue events.

## Aggregates

Aggregates compute numeric results from incoming events. Define them in the console or with `$foldstream->aggregates`.

| Method                           | Description                                            |
|----------------------------------|--------------------------------------------------------|
| `AggregateMethod::Count`         | Count event occurrences or values of a specified field |
| `AggregateMethod::CountDistinct` | Count distinct values of a field                       |
| `AggregateMethod::Sum`           | Sum an integer or decimal field                        |

For field-based aggregates, declare the field type (`FieldType::String`, `Integer`, `Decimal`, or `Boolean`). A sum
requires an integer or decimal field.

```php
use Foldstream\AggregateMethod;
use Foldstream\FieldType;

$revenue = $foldstream->aggregates->create(
    name: 'Revenue',
    event: 'purchase',
    method: AggregateMethod::Sum,
    field: 'value',
    type: FieldType::Decimal,
);
```

Read an aggregate using the ID returned when it was created:

```php
$total = $foldstream->aggregate($revenue->id)->read();
```

Values are `int` or `float`.

### Breakouts

A breakout calculates a separate result for each combination of property values. Use breakouts to provide
customer-specific, product-specific or device-specific analytics from a single definition.

```php
$shopRevenue = $foldstream->aggregates->create(
    name: 'Revenue by shop',
    event: 'purchase',
    field: 'value',
    type: FieldType::Decimal,
    method: AggregateMethod::Sum,
    breakout: ['shop_id'],
);

$total = $foldstream->aggregate($shopRevenue->id, 42)->read();
```

Definitions support up to five breakout fields, subject to your plan. Supply values in the order in which the fields
were defined. Breakout values are compared as text, and the SDK handles encoding. A combination no event has carried yet
reads as 0.

### List breakout combinations

Use a backend key to read recorded combinations and their current values in pages.

```php
$page = $foldstream->aggregates->breakouts($shopRevenue->id);
```

Each row lists the breakout values in field order. Pass the returned cursor as the last argument to fetch the next page, even after an empty page. Stop when the cursor is `"0"`.

### Stream all combinations

Subscribe once to receive each recorded combination and subsequent new or changed rows. Use the complete ordered tuple as the row key and replace the value on each update. A reconnect can repeat rows.

```php
foreach ($foldstream->streamBreakouts($shopRevenue->id) as $row) {
    var_dump($row['breakout'], $row['value']);
}
```

For browser access, use `mintToken(breakouts: [$shopRevenue->id])` on the server only when the viewer may see **every current and future combination**. Exact grants stay scoped to their original rows. The SDK token handler rejects aggregate-wide requests by default. Enable `allowBreakouts` only when your authorization callback validates these grants.

### Managing definitions

```php
$aggregates = $foldstream->aggregates->list();
$foldstream->aggregates->delete($revenue->id);
```

Aggregate definitions are immutable. Deleting an aggregate removes its results and throws a `ConflictException` while a
funnel references it.

Creation is subject to plan allowances. Field-based aggregates can receive historical values through backfill; the
definition's `backfilling` property says whether that is still pending.

## Funnels

Funnels measure progression through an ordered sequence of events. Each step references aggregate results, and
discriminator fields identify the entity progressing through the funnel.

```php
use Foldstream\FunnelStep;

$conversion = $foldstream->funnels->create(
    name: 'Shop 42 conversion',
    discriminators: ['user_id'],
    steps: [
        FunnelStep::within('1h', [$views->id, 42]),
        FunnelStep::within('7d', [$purchases->id, 42]),
    ],
);
```

Submit events with the same discriminator value to associate them with the same journey:

```php
$foldstream->track('product_view', ['shop_id' => 42, 'user_id' => 'user-123']);
$foldstream->track('purchase', ['shop_id' => 42, 'user_id' => 'user-123']);
```

Read the funnel by ID:

```php
$completions = $foldstream->funnel($conversion->id)->read();
```

The result is a list with one completion count per step, in definition order. Each step has a time window, given in
seconds, as text such as `30m`, `1h`, or `7d`, or as a `DateInterval`, up to 28 days. Pass several aggregates to
`FunnelStep::within()` to let a step match any of them.

## Funnel templates

Define a conversion funnel once and instantiate it for each customer, shop, or other entity. A template declares
parameters corresponding to breakout fields and leaves those values empty in its steps.

```php
$template = $foldstream->funnels->create(
    name: 'Shop conversion',
    discriminators: ['user_id'],
    parameters: ['shop_id'],
    steps: [
        FunnelStep::within('1h', [$views->id, '']),
        FunnelStep::within('7d', [$purchases->id, '']),
    ],
);

$instance = $foldstream->funnels->instantiate($template->id, ['shop_id' => 42]);

$completions = $foldstream->funnel($instance->id)->read();
```

Instantiating the same template with the same parameter values returns the same instance ID. The instance's `created`
property says whether the call created it.

Templates consume a funnel allowance; their instances do not. Each instance has its own completion counts. Read and
stream the instance ID, not the template ID.

```php
$funnels = $foldstream->funnels->list();

$foldstream->funnels->delete($instance->id); // Delete one instance
$foldstream->funnels->delete($template->id); // Delete the template and all remaining instances
```

Funnels and templates are immutable.

## Reading and streaming results

### Read once

```php
use Foldstream\Query;

$results = $foldstream->read(new Query(
    aggregates: [[$shopRevenueId, 42]],
    funnels: [$conversionInstanceId],
));

$revenue = $results->value($shopRevenueId, 42);
$steps = $results->funnel($conversionInstanceId);
```

Name an aggregate result as an array of its ID and breakout values, as an `AggregateRef`, or as text the way the HTTP
API names it (`'sold:42:eu'`).

### Stream

`stream()` returns a generator. It yields once every requested result has arrived, and again each time any of them
changes. Each `Results` is the latest observed value of each requested result.

```php
foreach ($foldstream->stream($query) as $results) {
    render($results->value($shopRevenueId, 42), $results->funnel($conversionInstanceId));
}
```

`$foldstream->aggregate($id, ...$breakout)->stream()` and `$foldstream->funnel($id)->stream()` follow a single result.

A stream blocks between changes and has no end of its own. Break out of the loop to stop it, or pass `timeout:` in
seconds to have it end by itself. It suits long-running processes such as workers and console commands; a web request
that needs the numbers once should call `read()`.

A stream reconnects automatically and keeps the most recent values during interruptions; those interruptions are
reported to `onError`, not thrown. It throws only when retrying cannot help, such as a revoked key or an unknown
aggregate.

Updates represent current aggregate and funnel values, observed about once a second, not a notification for every
ingested event. A stream follows up to 100 results.

## Secure browser access

Browser tokens grant temporary access to specific aggregate results and funnel instances, for pages that read results
with the [JavaScript SDK](https://github.com/swytchdb/foldstream-js). Your application determines which results each
authenticated user may access.

### Issue a scoped token

```php
$token = $foldstream->mintToken(
    aggregates: [[$shopRevenueId, $authorizedShopId]],
    funnels: [$authorizedFunnelInstanceId],
    expiresIn: 900,
);

echo json_encode($token);
```

The default lifetime is 15 minutes; the maximum is one hour.

### Token endpoint

`tokenEndpoint()` builds the endpoint a page's `tokenUrl` points at. It reads the scope the page requests and calls your
authorization function before issuing a token.

```php
$endpoint = $foldstream->tokenEndpoint(function (Query $requested) use ($user): Query|bool {
    if ($user === null) {
        return false;
    }

    return new Query(
        aggregates: [[SHOP_REVENUE_ID, $user->shopId]],
        funnels: [$user->funnelInstanceId],
    );
});

$response = $endpoint->handle($_SERVER['REQUEST_METHOD'], file_get_contents('php://input'));
$response->send();
```

In a framework, build its response from `$response->status`, `$response->headers` and `$response->body` in place of
`send()`.

The authorization function returns the scope to issue as a `Query`, `true` to approve exactly what the page asked for,
or `false` to deny. Return `true` only after validating every aggregate ID, its complete breakout combination, and every
funnel ID. Authentication alone does not establish access to a result.

### Seeding a page

A `Results` encodes with `json_encode()` to the JSON the JavaScript SDK accepts as its `initial` option, so a page can
render values the server has already read. Only serialize results the current user is authorized to see.

## Errors

Every failure is a `Foldstream\Exception\FoldstreamException` with a `status`, a message, and, for refused input, a
message per field in `fields`. Catch the base class, or a subclass for one kind of failure.

```php
use Foldstream\Exception\FoldstreamException;
use Foldstream\Exception\ForbiddenException;

try {
    $foldstream->aggregates->create(name: 'Purchases', event: 'purchase');
} catch (ForbiddenException $e) {
    // the plan allows no more aggregates
} catch (FoldstreamException $e) {
    error_log(sprintf('%s %d %s', $e->errorCode()->value, $e->status, $e->getMessage()));
}
```

| Exception               | Code           | HTTP status | Meaning                                               |
|-------------------------|----------------|-------------|-------------------------------------------------------|
| `NetworkException`      | `network`      | 0           | Network or transport failure, or a timeout            |
| `ConfigException`       | `config`       | 0           | Invalid SDK configuration, such as a missing key      |
| `BadRequestException`   | `bad_request`  | 400         | Malformed request                                     |
| `UnauthorizedException` | `unauthorized` | 401         | Missing or invalid credentials                        |
| `ForbiddenException`    | `forbidden`    | 403         | Insufficient permissions or plan allowance            |
| `NotFoundException`     | `not_found`    | 404         | Resource not found                                    |
| `ConflictException`     | `conflict`     | 409         | Operation conflicts with current resource state       |
| `InvalidException`      | `invalid`      | 422         | Input validation failed, at the API or before sending |
| `ServerException`       | `server`       | 5xx         | Server error                                          |

Building a `Query`, an `AggregateRef` or a `FunnelStep` from values that cannot name anything throws PHP's
`InvalidArgumentException`.

## API specification

The [OpenAPI specification](openapi/foldstream.v1.yaml) describes the developer API and event collector this SDK is
built from.

## Development

```sh
composer install
composer test
```

The tests run against a fake transport. To also run the integration test against a real project, which creates and then
deletes an aggregate and a funnel:

```sh
FOLDSTREAM_INTEGRATION=1 FOLDSTREAM_PROJECT=my-shop FOLDSTREAM_KEY=your-backend-key composer test
```

Set `FOLDSTREAM_API_URL` and `FOLDSTREAM_COLLECTOR_URL` to point it at another stack.

## License

MIT. See [LICENSE](LICENSE).

## Time series and presence

Current reads and streams show the current UTC interval. A 25-second activity window at five-second resolution includes the current interval and the next five. Use distinct visitor IDs for presence. For longer history, replace the activity window with rollups, each with a larger interval and longer retention. Range reads return up to 10,000 points with start times in Unix milliseconds.

```php
$active = $client->aggregates->create(name: 'Presence', event: 'heartbeat', field: 'visitor',
    type: \Foldstream\FieldType::String, method: \Foldstream\AggregateMethod::CountDistinct,
    series: ['interval' => '5s', 'retention' => '1h', 'activity_frequency' => '25s']);
$points = $client->series($active->id, (time() - 60) * 1000, time() * 1000, '5s');
```

## Integration provisioning

An integration can activate a new organization without a console account. Ask the administrator for an
organization contact email and explicit acceptance of the terms and privacy policy. Pass the version they
accepted. Persist the installation secret **before** making the first request. Load the same value for every
retry of that activation, including after a timeout.

```php
use Foldstream\Client;
use Foldstream\Credentials;

// Generate once. Save this pending state in protected server-side storage.
$secret = Client::installationSecret();

// After the pending state is saved, use the same arguments on every retry.
$credentials = Client::provision($publicKey, $secret, $organization, $contactEmail, $acceptedVersion);
$record = $credentials->export(); // Save securely before clearing the pending state.

// On later requests, load the saved record and construct a fresh client.
$client = Credentials::restore($record)->client();
$billing = $client->billing();
```

Only call these methods for an administrator authorized by your integration.

- `invitation()` returns the organization's reusable invitation URL.
- `choosePlan($plan, $currency)` returns `checkout_url`, the upgraded `plan` or a scheduled `pending_plan`
  with `pending_at`. Read `billing()` for confirmed terms, usage and available offers.
- `billingPortal()` returns a temporary URL for the organization’s existing billing customer.

Keep the record, installation secret, invitations and billing URLs out of logs and public responses.
Restored copies share the original organization. Local disconnection removes saved credentials and pending
state from the copy. Contact support using the organization contact address if credentials are lost.
