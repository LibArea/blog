<?php

declare(strict_types=1);

use App\Services\Security\RoleRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Назначение роли admin — только администратором (иначе кастомная роль
 * с правом user.manage повысила бы себя до admin).
 */
final class RoleAssignmentTest extends TestCase
{
    public function testAdminCanGrantAndRevokeAdmin(): void
    {
        $this->assertTrue(RoleRegistry::canAssignRole('admin', 'user', 'admin'));
        $this->assertTrue(RoleRegistry::canAssignRole('admin', 'admin', 'editor'));
        $this->assertTrue(RoleRegistry::canAssignRole('admin', 'editor', 'moderator'));
    }

    public function testNonAdminCannotGrantAdmin(): void
    {
        $this->assertFalse(RoleRegistry::canAssignRole('editor', 'user', 'admin'));
        $this->assertFalse(RoleRegistry::canAssignRole('custom-manager', 'editor', 'admin'));
        $this->assertFalse(RoleRegistry::canAssignRole('moderator', null, 'admin'));
    }

    public function testNonAdminCannotRevokeAdmin(): void
    {
        $this->assertFalse(RoleRegistry::canAssignRole('editor', 'admin', 'editor'));
        $this->assertFalse(RoleRegistry::canAssignRole('custom-manager', 'admin', 'user'));
    }

    public function testNonAdminCanManageOtherRoles(): void
    {
        $this->assertTrue(RoleRegistry::canAssignRole('editor', 'user', 'moderator'));
        $this->assertTrue(RoleRegistry::canAssignRole('custom-manager', 'editor', 'user'));
    }
}
