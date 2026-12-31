<?php

declare(strict_types=1);

use App\Bootstrap\ContainerFactory;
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
    private function registry(): FeedRegistry
    {
        $registry = ContainerFactory::getSingleton(FeedRegistry::class);
        if (!$registry instanceof FeedRegistry) {
            throw new \RuntimeException('FeedRegistry is not available');
        }

        return $registry;
    }

    protected function setUp(): void
    {
        $this->registry()->reset();
    }

    protected function tearDown(): void
    {
        $this->registry()->reset();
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
        $this->assertInstanceOf(LatestFeed::class, $this->registry()->get('latest'));
        $this->assertSame('latest', $this->registry()->default()->id());
    }

    public function testCustomProviderIsRegisteredAndOrdered(): void
    {
        $this->registry()->register($this->provider('hot', 20));
        $this->registry()->register($this->provider('top', 5));

        $ids = array_keys($this->registry()->all());

        $this->assertSame(['top', 'latest', 'hot'], $ids);
    }

    public function testGetReturnsProviderById(): void
    {
        $this->registry()->register($this->provider('hot'));

        $this->assertSame('hot', $this->registry()->get('hot')?->id());
        $this->assertNull($this->registry()->get('missing'));
    }

    public function testInvalidIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->registry()->register($this->provider('Hot Feed'));
    }

    public function testDuplicateIdIsRejected(): void
    {
        $this->registry()->register($this->provider('hot'));

        $this->expectException(InvalidArgumentException::class);
        $this->registry()->register($this->provider('hot'));
    }

    public function testResetRemovesCustomProviders(): void
    {
        $this->registry()->register($this->provider('hot'));
        $this->registry()->reset();

        $this->assertNull($this->registry()->get('hot'));
        $this->assertSame('latest', $this->registry()->default()->id());
    }
}
