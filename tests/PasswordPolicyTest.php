<?php

declare(strict_types=1);

use App\Services\Security\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testAcceptsReasonablePassword(): void
    {
        $this->assertNull(PasswordPolicy::check('StrongPass123', 'user@example.com', 'user'));
    }

    public function testRejectsShortPassword(): void
    {
        $this->assertNotNull(PasswordPolicy::check('Ab1', 'user@example.com'));
    }

    public function testRejectsPasswordWithoutDigits(): void
    {
        $this->assertNotNull(PasswordPolicy::check('ТолькоБуквы', 'user@example.com'));
    }

    public function testRejectsCommonPassword(): void
    {
        $this->assertNotNull(PasswordPolicy::check('password123'));
    }

    public function testRejectsPasswordEqualToEmailLocalPart(): void
    {
        $this->assertNotNull(PasswordPolicy::check('abcdefgh1', 'abcdefgh1@example.com'));
    }

    public function testRejectsPasswordEqualToUsername(): void
    {
        $this->assertNotNull(PasswordPolicy::check('Myname123', 'user@example.com', 'Myname123'));
    }
}
