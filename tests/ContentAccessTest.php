<?php

declare(strict_types=1);

use App\Services\Content\ContentAccess;
use PHPUnit\Framework\TestCase;

/**
 * Правило владения записью.
 *
 * Право типа (редактор, админ) открывает любую запись. Право создания
 * контента — только свою. Остальные не видят чужих и не правят свои.
 */
final class ContentAccessTest extends TestCase
{
    private function post(int $authorId): array
    {
        return ['id' => 10, 'type' => 'post', 'author_id' => $authorId];
    }

    public function testManagerCanEditAnyRecord(): void
    {
        $this->assertTrue(ContentAccess::canManage($this->post(5), 7, true, false));
        $this->assertTrue(ContentAccess::canManage($this->post(7), 7, true, false));
        $this->assertTrue(ContentAccess::canManage($this->post(5), 7, true, true));
    }

    public function testAuthorCanEditOwnRecord(): void
    {
        $this->assertTrue(ContentAccess::canManage($this->post(7), 7, false, true));
    }

    public function testAuthorCannotEditForeignRecord(): void
    {
        $this->assertFalse(ContentAccess::canManage($this->post(5), 7, false, true));
    }

    public function testWithoutCreateRightEvenOwnRecordIsReadOnly(): void
    {
        $this->assertFalse(ContentAccess::canManage($this->post(7), 7, false, false));
    }

    public function testCoAuthorIsTreatedAsAuthor(): void
    {
        $this->assertTrue(ContentAccess::canManage($this->post(5), 7, false, true, true));
        $this->assertFalse(ContentAccess::canManage($this->post(5), 7, false, false, true));
        $this->assertFalse(ContentAccess::canManage($this->post(5), 7, false, true, false));
    }
    public function testAnonymousNeverManages(): void
    {
        $this->assertFalse(ContentAccess::canManage($this->post(0), 0, false, true));
        $this->assertFalse(ContentAccess::canManage($this->post(0), 0, false, false));
    }

    public function testStringAuthorIdIsComparedAsInt(): void
    {
        $post = ['id' => 1, 'type' => 'post', 'author_id' => '7'];

        $this->assertTrue(ContentAccess::canManage($post, 7, false, true));
        $this->assertFalse(ContentAccess::canManage($post, 8, false, true));
    }
}
