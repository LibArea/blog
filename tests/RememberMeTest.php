<?php

declare(strict_types=1);

use App\Services\Auth\AuthService;
use PHPUnit\Framework\TestCase;

/**
 * «Запомнить меня»: cookie сессии должна жить 30 дней, а серверная сессия —
 * не умирать через 24 минуты, иначе пользователя выбрасывает на форму входа
 * при валидной cookie.
 */
final class RememberMeTest extends TestCase
{
    private array $cookies;

    protected function setUp(): void
    {
        $this->cookies = $_COOKIE;
    }

    protected function tearDown(): void
    {
        $_COOKIE = $this->cookies;
        ini_set('session.gc_maxlifetime', '1440');
    }

    public function testSessionCookieIsTemporaryWithoutRememberFlag(): void
    {
        unset($_COOKIE['mts_remember']);

        $config = $this->loadConfig();

        $this->assertSame(0, $config['session.options']['lifetime']);
    }

    public function testSessionCookieLivesAsLongAsRememberFlag(): void
    {
        $_COOKIE['mts_remember'] = '1';

        $config = $this->loadConfig();

        $this->assertSame(AuthService::REMEMBER_SECONDS, $config['session.options']['lifetime']);
        $this->assertSame((string) AuthService::REMEMBER_SECONDS, (string) ini_get('session.gc_maxlifetime'));
    }

    public function testRememberLifetimeMatchesThirtyDays(): void
    {
        $this->assertSame(30 * 24 * 60 * 60, AuthService::REMEMBER_SECONDS);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        $config = require dirname(__DIR__) . '/config/main.php';

        $this->assertIsArray($config);

        return $config;
    }
}
