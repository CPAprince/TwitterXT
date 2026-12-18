<?php

declare(strict_types=1);

namespace Twitter\Tweet\Application\Moderation\Exception;

use RuntimeException;
use Throwable;

/**
 * The moderation provider is temporarily unavailable: network error, timeout,
 * 5xx, rate limit (429) or a provider configuration problem.
 *
 * Not caused by the tweets in the batch, so the worker only backs off and retries
 * the same batch later; no tweet is marked as FAILED.
 */
final class ModerationProviderTransientException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
