<?php

declare(strict_types=1);

use App\Models\Db;
use App\Services\Content\PostAccess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Платный доступ: разбор цены, проверка покупки и выдача доступа.
 */
final class PostAccessPriceTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testParsePriceInputConvertsRublesToKopecks(): void
    {
        $this->assertSame(0, PostAccess::parsePriceInput(''));
        $this->assertSame(29900, PostAccess::parsePriceInput('299'));
        $this->assertSame(29950, PostAccess::parsePriceInput('299,5'));
        $this->assertSame(29999, PostAccess::parsePriceInput('299.99'));
        $this->assertSame(50, PostAccess::parsePriceInput('0.5'));
        $this->assertSame(100000000, PostAccess::parsePriceInput('1000000'));
        $this->assertNull(PostAccess::parsePriceInput('-1'));
        $this->assertNull(PostAccess::parsePriceInput('299.999'));
        $this->assertNull(PostAccess::parsePriceInput('abc'));
        $this->assertNull(PostAccess::parsePriceInput('1000000.01'));
    }

    public function testPaidPostIsHiddenFromGuestAndVisibleToAuthor(): void
    {
        $post = [
            'id' => 11,
            'type' => 'post',
            'visibility' => PostAccess::PUBLIC,
            'price' => 29900,
            'currency' => 'RUB',
            'author_id' => 5,
        ];

        $this->assertTrue(PostAccess::requiresPurchase($post));
        $this->assertFalse(PostAccess::canView($post, null));
        $this->assertTrue(PostAccess::canSeePage($post, null));
        $this->assertTrue(PostAccess::canView($post, ['id' => 5, 'role' => 'user']));
    }

    public function testHasPurchaseChecksActiveGrant(): void
    {
        $post = ['id' => 11, 'price' => 29900];

        $mock = new MockDatabase();
        $mock->rowsForNext([['x' => 1]]);
        Db::setAdapter($mock);

        $this->assertTrue(PostAccess::hasPurchase($post, ['id' => 7]));

        $queries = $mock->queries();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('access_grants', $queries[0][0]);
        $this->assertSame([7, 'post', 11], $queries[0][1]);

        $empty = new MockDatabase();
        Db::setAdapter($empty);
        $this->assertFalse(PostAccess::hasPurchase($post, ['id' => 7]));
    }

    public function testFreePostDoesNotTouchGrants(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $this->assertFalse(PostAccess::hasPurchase(['id' => 11, 'price' => 0], ['id' => 7]));
        $this->assertSame([], $mock->queries());
    }

    public function testCardExcerptDoesNotUseBodyOfPaidPostWithoutExcerpt(): void
    {
        $post = [
            'excerpt' => '',
            'content_json' => '{"blocks":[{"type":"paragraph","data":{"text":"Секретный текст"}}]}',
            'price' => 1000,
        ];

        $this->assertSame('', \App\Models\PostContent::cardExcerpt($post));
    }
}
