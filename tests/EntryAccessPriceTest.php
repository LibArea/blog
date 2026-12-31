<?php

declare(strict_types=1);

use App\Models\AccessGrant;
use App\Models\Db;
use App\Models\EntryAuthor;
use App\Models\SectionModerator;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Content\EntryAccess;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';
require_once __DIR__ . '/Support/SessionMock.php';

/**
 * Платный доступ: разбор цены, проверка покупки и выдача доступа.
 */
final class EntryAccessPriceTest extends TestCase
{
    private function access(): EntryAccess
    {
        $db = Db::adapter();
        $moderators = new SectionModerators(new SectionModerator($db));
        $gate = new Gate(new UserQuery($db), new User($db), $moderators);
        $policy = new ContentPolicy($gate, new Taxonomy($db), new EntryAuthor($db), $moderators);

        return new EntryAccess(new SessionMock(), new AccessGrant($db), new EntryAuthor($db), $policy);
    }

    protected function tearDown(): void
    {
        Db::setAdapter(null);
    }

    public function testParsePriceInputConvertsRublesToKopecks(): void
    {
        $this->assertSame(0, EntryAccess::parsePriceInput(''));
        $this->assertSame(29900, EntryAccess::parsePriceInput('299'));
        $this->assertSame(29950, EntryAccess::parsePriceInput('299,5'));
        $this->assertSame(29999, EntryAccess::parsePriceInput('299.99'));
        $this->assertSame(50, EntryAccess::parsePriceInput('0.5'));
        $this->assertSame(100000000, EntryAccess::parsePriceInput('1000000'));
        $this->assertNull(EntryAccess::parsePriceInput('-1'));
        $this->assertNull(EntryAccess::parsePriceInput('299.999'));
        $this->assertNull(EntryAccess::parsePriceInput('abc'));
        $this->assertNull(EntryAccess::parsePriceInput('1000000.01'));
    }

    public function testPaidPostIsHiddenFromGuestAndVisibleToAuthor(): void
    {
        $post = [
            'id' => 11,
            'type' => 'post',
            'visibility' => EntryAccess::PUBLIC,
            'price' => 29900,
            'currency' => 'RUB',
            'author_id' => 5,
        ];

        $this->assertTrue(EntryAccess::requiresPurchase($post));
        $this->assertFalse($this->access()->canView($post, null));
        $this->assertTrue($this->access()->canSeePage($post, null));
        $this->assertTrue($this->access()->canView($post, ['id' => 5, 'role' => 'user']));
    }

    public function testHasPurchaseChecksActiveGrant(): void
    {
        $post = ['id' => 11, 'price' => 29900];

        $mock = new MockDatabase();
        $mock->rowsForPrefix('SELECT `setting_key`, `setting_value` FROM `settings`', [
            ['setting_key' => 'site.blog_mode', 'setting_value' => 'personal'],
        ]);
        $mock->rowsForNext([['x' => 1]]);
        Db::setAdapter($mock);

        $this->assertTrue($this->access()->hasPurchase($post, ['id' => 7]));

        $grants = array_values(array_filter(
            $mock->queries(),
            static fn (array $query): bool => str_contains($query[0], 'access_grants')
        ));
        $this->assertCount(1, $grants);
        $this->assertStringContainsString('access_grants', $grants[0][0]);
        $this->assertSame([7, 'post', 11], $grants[0][1]);

        $empty = new MockDatabase();
        Db::setAdapter($empty);
        $this->assertFalse($this->access()->hasPurchase($post, ['id' => 7]));
    }

    public function testFreePostDoesNotTouchGrants(): void
    {
        $mock = new MockDatabase();
        Db::setAdapter($mock);

        $this->assertFalse($this->access()->hasPurchase(['id' => 11, 'price' => 0], ['id' => 7]));
        $this->assertSame([], $mock->queries());
    }

    public function testCardExcerptDoesNotUseBodyOfPaidPostWithoutExcerpt(): void
    {
        $post = [
            'excerpt' => '',
            'content_json' => '{"blocks":[{"type":"paragraph","data":{"text":"Секретный текст"}}]}',
            'price' => 1000,
        ];

        $this->assertSame('', \App\Models\EntryContent::cardExcerpt($post));
    }
}
