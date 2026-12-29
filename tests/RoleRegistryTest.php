<?php

declare(strict_types=1);

use App\Services\Security\RoleRegistry;
use PHPUnit\Framework\TestCase;

final class RoleRegistryTest extends TestCase
{
    public function testBaseRolesStayStable(): void
    {
        $this->assertSame(['user', 'moderator', 'editor', 'admin'], array_keys(RoleRegistry::base()));
    }

    public function testUnknownRoleUsesReadableFallback(): void
    {
        $this->assertSame('Reviewer', RoleRegistry::label('reviewer'));
    }

    public function testMediaUploadIsManagedCapability(): void
    {
        $this->assertContains('media.upload', RoleRegistry::MANAGED_CAPS);
    }
}
