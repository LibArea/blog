<?php

declare(strict_types=1);

use App\Services\Security\Gate;
use PHPUnit\Framework\TestCase;

/**
 * Проверка прав по capability: администратор получает всё, роль без прав —
 * ничего, неактивный аккаунт не получает прав даже при готовом массиве.
 */
final class GateTest extends TestCase
{
    public function testAdminGetsEveryCapability(): void
    {
        $this->assertTrue(Gate::allows(900001, 'content.edit', $this->user(900001, 'admin')));
        $this->assertTrue(Gate::allows(900001, 'settings.manage', $this->user(900001, 'admin')));
    }

    public function testEditorGetsContentCapabilitiesOnly(): void
    {
        $editor = $this->user(900002, 'editor');

        $this->assertTrue(Gate::allows(900002, 'content.edit', $editor));
        $this->assertFalse(Gate::allows(900002, 'user.manage', $editor));
    }

    public function testPlainUserHasNoAdminRights(): void
    {
        $this->assertFalse(Gate::allows(900003, 'content.edit', $this->user(900003, 'user')));
    }

    public function testInactiveAccountLosesRightsEvenWithPreparedArray(): void
    {
        $inactive = $this->user(900004, 'admin');
        $inactive['is_active'] = 0;

        $this->assertFalse(Gate::allows(900004, 'content.edit', $inactive));
    }

    public function testDeletedAccountLosesRights(): void
    {
        $deleted = $this->user(900005, 'moderator');
        $deleted['deleted_at'] = date('Y-m-d H:i:s');

        $this->assertFalse(Gate::allows(900005, 'comment.moderate', $deleted));
    }

    public function testUnknownCapabilityIsDenied(): void
    {
        // Администратор получает всё по роли, поэтому неизвестную возможность
        // проверяем на роли, которой раздают права из config/capabilities.php.
        $this->assertFalse(Gate::allows(900006, 'no.such.capability', $this->user(900006, 'editor')));
    }

    /**
     * @return array<string, mixed>
     */
    private function user(int $id, string $role): array
    {
        return [
            'id' => $id,
            'role' => $role,
            'username' => 'u' . $id,
            'is_active' => 1,
            'deleted_at' => null,
        ];
    }
}
