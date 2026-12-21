<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/TestApp.php';
require_once dirname(__DIR__) . '/Support/TestClient.php';

/**
 * База для регрессионных интеграционных проверок из ревизии.
 *
 * Стенд (песочница + сервер + БД) создаётся один раз на класс, а между
 * тестами возвращается к состоянию после установки через TestApp::reset().
 * Если тестовый MySQL недоступен, тесты пропускаются.
 */
abstract class ReviewTestCase extends TestCase
{
    protected ?TestApp $app = null;

    protected PDO $db;

    private static ?TestApp $sharedApp = null;

    private static string $skip = '';

    public static function setUpBeforeClass(): void
    {
        self::$skip = '';

        $env = TestApp::databaseEnv();
        if (!TestApp::databaseAvailable($env)) {
            self::$skip = 'MySQL недоступен — интеграционные тесты пропущены.';

            return;
        }

        try {
            self::$sharedApp = TestApp::create();
        } catch (Throwable $e) {
            self::$skip = 'Не удалось подготовить тестовый стенд: ' . $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::$sharedApp?->stop();
        self::$sharedApp = null;
    }

    protected function setUp(): void
    {
        if (self::$sharedApp === null) {
            if (self::$skip !== '' && !str_starts_with(self::$skip, 'Не удалось подготовить тестовый стенд')) {
                $this->markTestSkipped(self::$skip);
            }

            $this->fail(self::$skip !== '' ? self::$skip : 'Тестовый стенд не создан.');
        }

        $this->app = self::$sharedApp;
        $this->app->reset();
        $this->db = $this->app->pdo();
        self::assertMatchesRegularExpression('/^myblog_it_[a-f0-9]{8}$/D', $this->app->db);
        self::assertSame($this->app->db, $this->db->query('SELECT DATABASE()')->fetchColumn());
    }
}
