<?php

declare(strict_types=1);

use App\Services\Feed\FeedProvider;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\LatestFeed;
use PHPUnit\Framework\TestCase;

/**
 * Реестр лент главной: встроенная «свежая», регистрация плагинных,
 * порядок и защита от дублей.
 */
final class FeedRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        FeedRegistry::reset();
    }

    protected function tearDown(): void
    {
        FeedRegistry::reset();
    }

    private function provider(string $id, int $priority = 20): FeedProvider
    {
        return new class ($id, $priority) implements FeedProvider {
            public function __construct(private readonly string $feedId, private readonly int $weight)
            {
            }

            public function id(): string
            {
                return $this->feedId;
            }

            public function label(): string
            {
                return 'feed.' . $this->feedId;
            }

            public function page(int $limit, int $offset): array
            {
                return [[], 0];
            }

            public function priority(): int
            {
                return $this->weight;
            }
        };
    }

    public function testLatestIsRegisteredByDefault(): void
    {
        $this->assertInstanceOf(LatestFeed::class, FeedRegistry::get('latest'));
        $this->assertSame('latest', FeedRegistry::default()->id());
    }

    public function testCustomProviderIsRegisteredAndOrdered(): void
    {
        FeedRegistry::register($this->provider('hot', 20));
        FeedRegistry::register($this->provider('top', 5));

        $ids = array_keys(FeedRegistry::all());

        $this->assertSame(['top', 'latest', 'hot'], $ids);
    }

    public function testGetReturnsProviderById(): void
    {
        FeedRegistry::register($this->provider('hot'));

        $this->assertSame('hot', FeedRegistry::get('hot')?->id());
        $this->assertNull(FeedRegistry::get('missing'));
    }

    public function testInvalidIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FeedRegistry::register($this->provider('Hot Feed'));
    }

    public function testDuplicateIdIsRejected(): void
    {
        FeedRegistry::register($this->provider('hot'));

        $this->expectException(InvalidArgumentException::class);
        FeedRegistry::register($this->provider('hot'));
    }

    public function testResetRemovesCustomProviders(): void
    {
        FeedRegistry::register($this->provider('hot'));
        FeedRegistry::reset();

        $this->assertNull(FeedRegistry::get('hot'));
        $this->assertSame('latest', FeedRegistry::default()->id());
    }
}
