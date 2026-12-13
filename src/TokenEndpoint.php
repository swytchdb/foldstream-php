<?php

declare(strict_types=1);

namespace Foldstream;

use Foldstream\Exception\FoldstreamException;
use Foldstream\Exception\InvalidException;

/**
 * The endpoint a page built with the JavaScript SDK points its tokenUrl at. The page posts the results it wants
 * to read; the endpoint asks your authorize function and answers with a token for what it allows.
 *
 *     $endpoint = $foldstream->tokenEndpoint(function (Foldstream\Query $requested) use ($user) {
 *         if ($user === null) {
 *             return false;
 *         }
 *         // Whatever the page asked for, this user reads their own shop's revenue and nothing else.
 *         return new Foldstream\Query(aggregates: [['revenue', $user->shopId]]);
 *     });
 *
 *     $endpoint->handle($_SERVER['REQUEST_METHOD'], file_get_contents('php://input'))->send();
 *
 * The authorize function is given what the page asked for. It returns the Query to mint a token for, true to mint
 * exactly what was asked, or false to refuse.
 *
 * It is the only thing between a visitor and the project's numbers. Check who is asking, and before returning
 * true check every aggregate ID, every breakout value (a shop ID, an account ID) and every funnel ID asked for:
 * being signed in does not by itself make a result that user's to see.
 */
final class TokenEndpoint
{
    private const HEADERS = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];

    /**
     * @param \Closure(Query): (Query|bool) $authorize
     * @param int|null                      $expiresIn Each token's lifetime in seconds: 900 when null, 3600 at
     *                                                 most.
     */
    public function __construct(
        private readonly Client $client,
        private readonly \Closure $authorize,
        private readonly ?int $expiresIn = null,
        private readonly bool $allowBreakouts = false,
    ) {
    }

    /**
     * Answers one request for a token.
     *
     * An exception your authorize function throws passes through. A failure to mint does not: the answer is 502,
     * and $failure holds the exception for your logs.
     *
     * @param string                  $method  The request's method.
     * @param string                  $body    The request's body.
     * @param FoldstreamException|null $failure Set to what went wrong when the answer is 502.
     */
    public function handle(string $method, string $body, ?FoldstreamException &$failure = null): TokenResponse
    {
        $failure = null;
        if (strtoupper($method) !== 'POST') {
            return $this->respond(405, ['error' => 'Ask for a token with POST.'], ['Allow' => 'POST']);
        }
        try {
            $requested = self::scope($body);
        } catch (\InvalidArgumentException|\JsonException) {
            return $this->respond(400, [
                'error' => 'Send what to read as JSON: { "aggregates": […], "funnels": […] }.',
            ]);
        }
        if ($requested->breakouts !== [] && !$this->allowBreakouts) {
            return $this->respond(403, ['error' => 'Aggregate-wide subscriptions are disabled.']);
        }
        $allowed = ($this->authorize)($requested);
        if ($allowed === false) {
            return $this->respond(403, ['error' => 'You may not read this.']);
        }
        if ($allowed === true) {
            $allowed = $requested;
        }
        try {
            $token = $this->client->mintToken($allowed->aggregates, $allowed->funnels, $this->expiresIn, $allowed->breakouts);
        } catch (InvalidException $e) {
            return $this->respond(422, ['error' => 'invalid input', 'fields' => (object) $e->fields]);
        } catch (FoldstreamException $e) {
            $failure = $e;

            return $this->respond(502, ['error' => 'A token could not be minted.']);
        }

        return $this->respond(200, $token);
    }

    /**
     * Reads what a page asks to read: aggregates as IDs, as references the way the HTTP API names them, or as
     * {"id", "breakout"} objects, and funnels as IDs.
     */
    private static function scope(string $body): Query
    {
        $data = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \InvalidArgumentException('not an object');
        }
        $aggregates = [];
        foreach ((array) ($data['aggregates'] ?? []) as $entry) {
            if (is_string($entry)) {
                $aggregates[] = AggregateRef::parse($entry);
                continue;
            }
            if (!is_array($entry) || !is_string($entry['id'] ?? null)) {
                throw new \InvalidArgumentException('an aggregate without an id');
            }
            $breakout = [];
            foreach ((array) ($entry['breakout'] ?? []) as $value) {
                if (!is_scalar($value)) {
                    throw new \InvalidArgumentException('a breakout value that is not text');
                }
                $breakout[] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
            $aggregates[] = new AggregateRef($entry['id'], $breakout);
        }

        return new Query($aggregates, (array) ($data['funnels'] ?? []), (array) ($data['breakouts'] ?? []));
    }

    /**
     * @param array<string, string> $headers
     */
    private function respond(int $status, mixed $body, array $headers = []): TokenResponse
    {
        return new TokenResponse(
            $status,
            self::HEADERS + $headers,
            json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        );
    }
}
