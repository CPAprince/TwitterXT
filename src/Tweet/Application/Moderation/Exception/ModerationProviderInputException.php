<?php

declare(strict_types=1);

namespace Twitter\Tweet\Application\Moderation\Exception;

use RuntimeException;

/**
 * The provider rejected the request because of its content (e.g. HTTP 400/413/422)
 * or returned a response that does not match the input.
 *
 * One of the tweets in the batch may be the cause, so the processor retries the
 * items one by one and marks as FAILED only the tweet that fails on its own.
 */
final class ModerationProviderInputException extends RuntimeException {}
