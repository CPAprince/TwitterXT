<?php

declare(strict_types=1);

namespace Twitter\Tweet\Application\Moderation;

use Throwable;
use Twitter\Tweet\Application\Moderation\Exception\ModerationProviderInputException;
use Twitter\Tweet\Application\Moderation\Exception\ModerationProviderTransientException;

final class ModerationFlushProcessor implements ModerationFlushProcessorInterface
{
    public function __construct(
        private readonly ModerationConfig $config,
        private readonly ModerationTweetSourceInterface $tweetSource,
        private readonly TweetTextTokenEstimator $tokenEstimator,
        private readonly ModerationBatchBuilder $batchBuilder,
        private readonly ModerationRateLimiterInterface $rateLimiter,
        private readonly TweetModerationProviderInterface $provider,
        private readonly ModerationStatusUpdaterInterface $statusUpdater,
        private readonly ModeratedTweetsCacheInvalidatorInterface $cacheInvalidator,
    ) {}

    public function processOnce(): ModerationFlushReport
    {
        $candidates = $this->tweetSource->findPending($this->config->workerMaxFetchItems);

        if ([] === $candidates) {
            return ModerationFlushReport::empty();
        }

        $batchItems = $this->toBatchItems($candidates);
        $batch = $this->batchBuilder->build($batchItems);

        if (null === $batch) {
            return ModerationFlushReport::empty();
        }

        $rateLimitResult = $this->rateLimiter->reserveCapacity($batch->estimatedTokens);

        if (!$rateLimitResult->allowed) {
            return ModerationFlushReport::rateLimitDenied(
                $rateLimitResult->reason ?? 'unknown',
                $batch->count(),
                $batch->estimatedTokens,
            );
        }

        $poisonIds = [];
        $errorMessage = null;
        $retryAfterSeconds = null;

        try {
            $decisions = $this->provider->moderateBatch($batch->items);
        } catch (ModerationProviderInputException) {
            // Some tweet in the batch may be the cause: retry the items one by one,
            // so only the tweet that also fails on its own is marked FAILED.
            [$decisions, $poisonIds, $transientError] = $this->moderateItemsOneByOne($batch->items);

            if (null !== $transientError) {
                $errorMessage = $transientError->getMessage();
                $retryAfterSeconds = $transientError->retryAfterSeconds;
            }
        } catch (ModerationProviderTransientException $e) {
            // Provider outage, timeout or rate limit: not the tweets' fault, keep them PENDING.
            return ModerationFlushReport::failure($e->getMessage(), retryAfterSeconds: $e->retryAfterSeconds);
        } catch (Throwable $e) {
            // Unknown error: treat as transient, never discard tweets because of it.
            return ModerationFlushReport::failure($e->getMessage());
        }

        [$approvedIds, $rejectedIds] = $this->splitDecisionIds($decisions);

        $appliedDecisions = [] !== $decisions ? $this->statusUpdater->apply($decisions) : [];

        $approvedAuthorIds = [];
        foreach ($appliedDecisions as $decision) {
            if ($decision->approved && '' !== $decision->userId) {
                $approvedAuthorIds[] = $decision->userId;
            }
        }

        if ([] !== $approvedAuthorIds) {
            $this->cacheInvalidator->invalidateAuthorFeeds(array_values(array_unique($approvedAuthorIds)));
        }

        $processedIds = array_merge($approvedIds, $rejectedIds);

        if (null !== $errorMessage) {
            return ModerationFlushReport::failure(
                $errorMessage,
                $poisonIds,
                $retryAfterSeconds,
                totalProcessed: count($processedIds),
                approvedCount: count($approvedIds),
                rejectedCount: count($rejectedIds),
            );
        }

        $isFullBatch = count($candidates) >= $this->config->workerMaxFetchItems
            || count($processedIds) >= $this->config->batchMaxItems;

        return ModerationFlushReport::success(
            totalProcessed: count($processedIds),
            approvedCount: count($approvedIds),
            rejectedCount: count($rejectedIds),
            estimatedTokens: $batch->estimatedTokens,
            isFullBatch: $isFullBatch,
            poisonTweetIds: $poisonIds,
        );
    }

    /**
     * @param list<ModerationTweetCandidate> $candidates
     *
     * @return list<ModerationBatchItem>
     */
    private function toBatchItems(array $candidates): array
    {
        $items = [];

        foreach ($candidates as $candidate) {
            $items[] = new ModerationBatchItem(
                tweetId: $candidate->tweetId,
                text: $candidate->text,
                estimatedTokens: $this->tokenEstimator->estimate($candidate->text),
                moderationVersion: $candidate->moderationVersion,
                userId: $candidate->userId,
            );
        }

        return $items;
    }

    /**
     * @param list<ModerationDecision> $decisions
     *
     * @return array{list<string>, list<string>}
     */
    private function splitDecisionIds(array $decisions): array
    {
        $approvedIds = [];
        $rejectedIds = [];

        foreach ($decisions as $decision) {
            if ($decision->approved) {
                $approvedIds[] = $decision->tweetId;
            } else {
                $rejectedIds[] = $decision->tweetId;
            }
        }

        return [$approvedIds, $rejectedIds];
    }

    /**
     * Moderates each item in its own request after the whole batch was rejected as invalid input.
     *
     * An item that is rejected again on its own is a "poison" tweet and is marked FAILED.
     * A transient error stops the isolation: remaining items stay PENDING for the next run.
     *
     * The extra requests are not reserved in the rate limiter: input errors are rare and the
     * isolation is bounded by the batch size.
     *
     * @param list<ModerationBatchItem> $items
     *
     * @return array{list<ModerationDecision>, list<string>, ?ModerationProviderTransientException}
     */
    private function moderateItemsOneByOne(array $items): array
    {
        $decisions = [];
        $poisonIds = [];
        $transientError = null;

        foreach ($items as $item) {
            try {
                array_push($decisions, ...$this->provider->moderateBatch([$item]));
            } catch (ModerationProviderInputException) {
                $poisonIds[] = $item->tweetId;
            } catch (ModerationProviderTransientException $e) {
                $transientError = $e;
                break;
            } catch (Throwable $e) {
                $transientError = new ModerationProviderTransientException($e->getMessage(), null, $e);
                break;
            }
        }

        if ([] !== $poisonIds) {
            $this->statusUpdater->markFailed($poisonIds);
        }

        return [$decisions, $poisonIds, $transientError];
    }
}
