<?php

declare(strict_types=1);

use App\Services\Security\Gate;
use PHPUnit\Framework\TestCase;

/**
 * Слияние конфига прав с переключателями из админки.
 *
 * Конфиг остаётся базой; переключатель может выдать право роли или снять его.
 * Администратор не участвует: у него доступно всё.
 */
final class GateRoleCapsTest extends TestCase
{
    private function config(): array
    {
        return [
            'user' => [],
            'moderator' => ['comment.moderate'],
            'editor' => ['comment.moderate', 'content.create', 'content.edit'],
            'admin' => [],
        ];
    }

    public function testOverrideGrantsCapabilityToUser(): void
    {
        $merged = Gate::merge($this->config(), [
            'user' => ['content.create' => true],
        ]);

        $this->assertContains('content.create', $merged['user']);
        $this->assertNotContains('content.edit', $merged['user']);
    }

    public function testOverrideGrantsMediaUploadCapability(): void
    {
        $merged = Gate::merge($this->config(), [
            'user' => ['media.upload' => true],
        ]);

        $this->assertContains('media.upload', $merged['user']);
    }

    public function testOverrideRevokesCapability(): void
    {
        $merged = Gate::merge($this->config(), [
            'editor' => ['content.edit' => false],
        ]);

        $this->assertNotContains('content.edit', $merged['editor']);
        $this->assertContains('content.create', $merged['editor']);
    }

    public function testOverrideCanGrantAndRevokeTogether(): void
    {
        $merged = Gate::merge($this->config(), [
            'editor' => ['content.edit' => false, 'content.create' => true],
        ]);

        $this->assertSame(['comment.moderate', 'content.create'], $merged['editor']);
    }

    public function testAdminOverridesAreIgnored(): void
    {
        $merged = Gate::merge($this->config(), [
            'admin' => ['content.edit' => false],
        ]);

        $this->assertSame([], $merged['admin']);
    }

    public function testEmptyOverridesKeepConfig(): void
    {
        $this->assertSame($this->config(), Gate::merge($this->config(), []));
    }
}
