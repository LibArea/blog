<?php

declare(strict_types=1);

use App\Contracts\UrlRouter as UrlRouterContract;
use App\Models\HlebUrlRouterAdapter;
use App\Models\UrlRouter;
use PHPUnit\Framework\TestCase;

/**
 * Фасад UrlRouter: делегирование контракту и подмена для тестов.
 */
final class UrlRouterTest extends TestCase
{
    protected function tearDown(): void
    {
        UrlRouter::setAdapter(null);
    }

    public function testDefaultAdapterIsHleb(): void
    {
        $this->assertInstanceOf(HlebUrlRouterAdapter::class, UrlRouter::adapter());
    }

    public function testRouteDelegatesToAdapter(): void
    {
        $calls = [];
        $mock = new class (static function (string $name, array $params, string $method) use (&$calls): void {
            $calls[] = [$name, $params, $method];
        }) implements UrlRouterContract {
            /** @param \Closure(string, array<string, scalar>, string): void $record */
            public function __construct(private \Closure $record)
            {
            }

            public function route(string $name, array $params = [], string $method = 'get'): string
            {
                ($this->record)($name, $params, $method);

                return '/mock/' . $name;
            }

            public function warmCache(): void
            {
            }
        };

        UrlRouter::setAdapter($mock);

        $url = UrlRouter::route('post', ['slug' => 'hello'], 'POST');

        $this->assertSame('/mock/post', $url);
        $this->assertSame([['post', ['slug' => 'hello'], 'POST']], $calls);
    }

    public function testResetReturnsDefaultAdapter(): void
    {
        $mock = new class () implements UrlRouterContract {
            public function route(string $name, array $params = [], string $method = 'get'): string
            {
                return '/mock';
            }

            public function warmCache(): void
            {
            }
        };

        UrlRouter::setAdapter($mock);
        $this->assertSame($mock, UrlRouter::adapter());

        UrlRouter::setAdapter(null);
        $this->assertInstanceOf(HlebUrlRouterAdapter::class, UrlRouter::adapter());
    }
}
