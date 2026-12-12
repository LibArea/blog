<?php

declare(strict_types=1);

use App\Services\Comments\NotificationRules;
use PHPUnit\Framework\TestCase;

/**
 * Кому не нужно письмо о комментарии: автору этого же комментария.
 */
final class NotificationRulesTest extends TestCase
{
    public function testSameAddressCountsAsOwnComment(): void
    {
        $this->assertTrue(NotificationRules::isOwnComment('owner@example.com', null, 'owner@example.com', null));
        $this->assertTrue(NotificationRules::isOwnComment(' Owner@Example.com ', null, 'owner@example.com', null));
        $this->assertTrue(NotificationRules::isOwnComment('owner@example.com', 5, 'owner@example.com', 5));
    }

    public function testSameAccountCountsEvenFromAnotherAddress(): void
    {
        $this->assertTrue(NotificationRules::isOwnComment('admin@site.test', 5, 'owner@example.com', 5));
    }

    public function testOtherPeopleStillGetMail(): void
    {
        $this->assertFalse(NotificationRules::isOwnComment('reader@example.com', 7, 'owner@example.com', 1));
        $this->assertFalse(NotificationRules::isOwnComment('', null, 'owner@example.com', 1));
    }

    public function testGuestWithoutAccountIsComparedByAddressOnly(): void
    {
        $this->assertFalse(NotificationRules::isOwnComment('guest@example.com', null, 'owner@example.com', null));
        $this->assertFalse(NotificationRules::isOwnComment('', null, '', null));
    }
}
