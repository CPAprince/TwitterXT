<?php

declare(strict_types=1);

namespace Twitter\Tweet\Application\Moderation;

use Twitter\Tweet\Application\Moderation\Exception\ModerationProviderInputException;
use Twitter\Tweet\Application\Moderation\Exception\ModerationProviderTransientException;

interface TweetModerationProviderInterface
{
    /**
     * @param ModerationBatchItem[] $items
     *
     * @return ModerationDecision[]
     *
     * @throws ModerationProviderTransientException when the provider is temporarily unavailable
     * @throws ModerationProviderInputException     when the request was rejected because of its content
     */
    public function moderateBatch(array $items): array;
}
