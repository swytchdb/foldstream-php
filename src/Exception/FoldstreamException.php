<?php

declare(strict_types=1);

namespace Foldstream\Exception;

use Foldstream\Http\Response;

/**
 * What every method of the SDK throws when it fails. Catch this to catch them all, or one of its subclasses
 * (NotFoundException, ConflictException, …) for one kind of failure.
 */
abstract class FoldstreamException extends \RuntimeException
{
    /**
     * @param int                   $status The HTTP status of the answer, or 0 when there was none.
     * @param array<string, string> $fields A message per part of the input, when the API refuses it as invalid.
     */
    final public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly array $fields = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    abstract public function errorCode(): ErrorCode;

    /**
     * Whether asking again might succeed.
     */
    public function isTemporary(): bool
    {
        return $this instanceof NetworkException
            || $this instanceof ServerException
            || $this->status === 408
            || $this->status === 429;
    }

    /**
     * Turns an answer that is not a success into the exception for its status, with the message the API gives.
     */
    public static function fromResponse(Response $response): self
    {
        $message = '';
        $fields = [];
        $body = json_decode($response->body, true);
        if (is_array($body)) {
            if (is_string($body['error'] ?? null)) {
                $message = $body['error'];
            }
            if (is_array($body['fields'] ?? null)) {
                foreach ($body['fields'] as $name => $text) {
                    if (is_string($text)) {
                        $fields[(string) $name] = $text;
                    }
                }
            }
        }
        if ($message === '') {
            $message = "The API answered {$response->status}.";
        }
        $class = match (true) {
            $response->status === 401 => UnauthorizedException::class,
            $response->status === 403 => ForbiddenException::class,
            $response->status === 404 => NotFoundException::class,
            $response->status === 409 => ConflictException::class,
            $response->status === 422 => InvalidException::class,
            $response->status >= 500 => ServerException::class,
            default => BadRequestException::class,
        };

        return new $class($message, $response->status, $fields);
    }
}
