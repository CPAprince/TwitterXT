<?php

declare(strict_types=1);

namespace Twitter\Tests\Tweet\Infrastructure\Moderation;

use Nyholm\Psr7\Response;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Exceptions\RateLimitException;
use OpenAI\Exceptions\ServerException;
use OpenAI\Responses\Moderations\CreateResponse;
use OpenAI\Testing\ClientFake;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;
use Twitter\Tweet\Application\Moderation\Exception\ModerationProviderInputException;
use Twitter\Tweet\Application\Moderation\Exception\ModerationProviderTransientException;
use Twitter\Tweet\Application\Moderation\ModerationBatchItem;
use Twitter\Tweet\Application\Moderation\ModerationConfig;
use Twitter\Tweet\Application\Moderation\ModerationMode;
use Twitter\Tweet\Infrastructure\Moderation\OpenAiTweetModerationProvider;

#[Group('unit')]
#[CoversClass(OpenAiTweetModerationProvider::class)]
final class OpenAiTweetModerationProviderTest extends TestCase
{
    // ── constructor / lazy init ───────────────────────────────────────────────

    #[Test]
    public function canBeInstantiatedWithoutApiKey(): void
    {
        $config = $this->makeConfig(apiKey: null);
        $provider = new OpenAiTweetModerationProvider($config);

        self::assertInstanceOf(OpenAiTweetModerationProvider::class, $provider);
    }

    #[Test]
    public function throwsRuntimeExceptionWhenModerateBatchCalledWithoutApiKey(): void
    {
        $config = $this->makeConfig(apiKey: null);
        $provider = new OpenAiTweetModerationProvider($config);
        $items = [new ModerationBatchItem('tweet-1', 'Hello world', 3, 1)];

        $this->expectException(ModerationProviderTransientException::class);
        $this->expectExceptionMessageMatches('/OPENAI_API_KEY is not configured/');

        $provider->moderateBatch($items);
    }

    // ── moderateBatch ─────────────────────────────────────────────────────────

    #[Test]
    public function returnsApprovedDecisionWhenContentIsNotFlagged(): void
    {
        // Arrange
        $provider = $this->makeProviderWithFakeClient(flagged: false);
        $items = [new ModerationBatchItem('tweet-1', 'Hello world', 3, 1)];

        // Act
        $decisions = $provider->moderateBatch($items);

        // Assert
        self::assertCount(1, $decisions);
        self::assertSame('tweet-1', $decisions[0]->tweetId);
        self::assertTrue($decisions[0]->approved);
        self::assertNull($decisions[0]->reason);
    }

    #[Test]
    public function returnsRejectedDecisionWhenContentIsFlagged(): void
    {
        // Arrange
        $provider = $this->makeProviderWithFakeClient(flagged: true);
        $items = [new ModerationBatchItem('tweet-2', 'Harmful content', 4, 1)];

        // Act
        $decisions = $provider->moderateBatch($items);

        // Assert
        self::assertCount(1, $decisions);
        self::assertSame('tweet-2', $decisions[0]->tweetId);
        self::assertFalse($decisions[0]->approved);
        self::assertNotNull($decisions[0]->reason);
    }

    #[Test]
    public function returnsEmptyArrayForEmptyInput(): void
    {
        // The client should never be called when input is empty
        $provider = $this->makeProviderWithFakeClient(flagged: false);
        $decisions = $provider->moderateBatch([]);

        self::assertSame([], $decisions);
    }

    #[Test]
    public function throwsRuntimeExceptionWhenApiReturnsFewerResultsThanInputs(): void
    {
        // Arrange – two items but API returns only one result (Bug 2 guard)
        $provider = $this->makeProviderWithFakeClient(flagged: false, responseCount: 1);
        $items = [
            new ModerationBatchItem('tweet-1', 'Text A', 3, 1),
            new ModerationBatchItem('tweet-2', 'Text B', 3, 1),
        ];

        // Act & Assert
        $this->expectException(ModerationProviderInputException::class);
        $this->expectExceptionMessageMatches('/returned 1 result\(s\) for 2 input\(s\)/');

        $provider->moderateBatch($items);
    }

    #[Test]
    public function preservesTweetIdOrderFromInputItems(): void
    {
        // Arrange – three items; each result maps by index
        $provider = $this->makeProviderWithFakeClient(flagged: false, itemCount: 3);
        $items = [
            new ModerationBatchItem('t-first', 'A', 2, 1),
            new ModerationBatchItem('t-second', 'B', 2, 1),
            new ModerationBatchItem('t-third', 'C', 2, 1),
        ];

        // Act
        $decisions = $provider->moderateBatch($items);

        // Assert
        self::assertSame('t-first', $decisions[0]->tweetId);
        self::assertSame('t-second', $decisions[1]->tweetId);
        self::assertSame('t-third', $decisions[2]->tweetId);
    }

    #[Test]
    public function mapsRateLimitExceptionToTransientExceptionWithRetryAfter(): void
    {
        $response = new Response(429, ['Retry-After' => '15']);
        $exception = $this->captureException(new RateLimitException($response));

        self::assertInstanceOf(ModerationProviderTransientException::class, $exception);
        self::assertSame(15, $exception->retryAfterSeconds);
        self::assertSame('OpenAI rate limit exceeded (Retry-After: 15 seconds).', $exception->getMessage());
    }

    #[Test]
    public function mapsServerErrorToTransientException(): void
    {
        $exception = $this->captureException(new ServerException(new Response(503)));

        self::assertInstanceOf(ModerationProviderTransientException::class, $exception);
        self::assertNull($exception->retryAfterSeconds);
    }

    #[Test]
    public function mapsBadRequestToInputException(): void
    {
        $exception = $this->captureException(
            new ErrorException(['message' => 'Invalid input', 'type' => 'invalid_request_error', 'code' => null], new Response(400)),
        );

        self::assertInstanceOf(ModerationProviderInputException::class, $exception);
        self::assertStringContainsString('HTTP 400', $exception->getMessage());
    }

    #[Test]
    public function mapsAuthenticationErrorToTransientException(): void
    {
        $exception = $this->captureException(
            new ErrorException(['message' => 'Incorrect API key', 'type' => 'invalid_request_error', 'code' => 'invalid_api_key'], new Response(401)),
        );

        self::assertInstanceOf(ModerationProviderTransientException::class, $exception);
    }

    #[Test]
    public function extractsFlaggedCategoriesAndSetsReason(): void
    {
        $provider = $this->makeProviderWithFakeClient(
            flagged: true,
            categories: ['hate' => true, 'violence' => true],
        );
        $items = [new ModerationBatchItem('tweet-2', 'Harmful content', 4, 1)];

        $decisions = $provider->moderateBatch($items);

        self::assertCount(1, $decisions);
        self::assertFalse($decisions[0]->approved);
        self::assertSame(['hate', 'violence'], $decisions[0]->categories);
        self::assertSame('Flagged: hate, violence', $decisions[0]->reason);
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    private function captureException(Throwable $clientError): Throwable
    {
        $provider = new OpenAiTweetModerationProvider($this->makeConfig(apiKey: null), new ClientFake([$clientError]));

        try {
            $provider->moderateBatch([new ModerationBatchItem('tweet-1', 'Test', 2, 1)]);
        } catch (Throwable $e) {
            return $e;
        }

        self::fail('Expected moderateBatch() to throw.');
    }

    /**
     * Creates a provider with a fake API client injected via reflection.
     * The fake client returns `$responseCount` results, each with `flagged = $flagged`.
     * When $responseCount is null it defaults to $itemCount (matching response).
     *
     * Uses OpenAI\Testing\ClientFake so the property type (ClientContract) is satisfied.
     *
     * @param array<string, bool> $categories
     */
    private function makeProviderWithFakeClient(
        bool $flagged,
        int $itemCount = 1,
        ?int $responseCount = null,
        array $categories = [],
    ): OpenAiTweetModerationProvider {
        $responseCount ??= $itemCount;

        $categoryScores = [];
        foreach ($categories as $k => $v) {
            $categoryScores[$k] = $v ? 0.99 : 0.01;
        }

        // Build minimal result attributes – categories/scores empty, only flagged matters
        $resultAttributes = array_fill(
            0,
            $responseCount,
            ['categories' => $categories, 'category_scores' => $categoryScores, 'flagged' => $flagged]
        );

        $response = CreateResponse::from(
            ['id' => 'modr-test', 'model' => 'omni-moderation-latest', 'results' => $resultAttributes],
            CreateResponse::fakeResponseMetaInformation(),
        );

        // ClientFake implements ClientContract and queues pre-built responses
        $clientFake = new ClientFake([$response]);

        return new OpenAiTweetModerationProvider($this->makeConfig(apiKey: null), $clientFake);
    }

    private function makeConfig(?string $apiKey = 'sk-test'): ModerationConfig
    {
        return new ModerationConfig(
            mode: ModerationMode::LIVE,
            provider: 'openai',
            model: 'omni-moderation-latest',
            apiKey: $apiKey,
            batchMaxItems: 10,
            batchSoftTokenCap: 1_000,
            batchHardTokenCap: 2_000,
            batchFlushIntervalMs: 500,
            limitRpm: 60,
            limitTpm: 100_000,
            limitRpd: 1_000,
            demoApprovePercent: 80,
            redisRateReqPrefix: 'moderation:rate:req:',
            redisRateTokPrefix: 'moderation:rate:tok:',
            redisRateReqDayPrefix: 'moderation:rate:day:',
            workerIdleSleepMs: 1_000,
            workerLockTtlSeconds: 60,
            workerMaxFetchItems: 100,
        );
    }
}
