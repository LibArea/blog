<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/TestApp.php';
require_once dirname(__DIR__) . '/Support/TestClient.php';

/**
 * База для регрессионных интеграционных проверок из ревизии.
 *
 * Как и остальные интеграционные тесты, пропускается, если тестовый MySQL
 * недоступен. TestApp создаёт отдельную базу и песочницу приложения, поэтому
 * тест выполняется в изолированном окружении и не трогает рабочие данные.
 */
abstract class ReviewTestCase extends TestCase
{
    protected ?TestApp $app = null;

    protected PDO $db;

    /** @var bool|null true — тестовая БД была доступна на время прогона. */
    private static ?bool $dbAvailable = null;

    protected function setUp(): void
    {
        if (self::$dbAvailable === null) {
            self::$dbAvailable = TestApp::databaseAvailable(TestApp::databaseEnv());
        }

        if (!self::$dbAvailable) {
            $this->markTestSkipped('MySQL недоступен — интеграционные тесты пропущены.');
        }

        $this->app = TestApp::create();
        self::assertMatchesRegularExpression('/^myblog_it_[a-f0-9]{8}$/D', $this->app->db);
        $this->db = $this->app->pdo();
        self::assertSame($this->app->db, $this->db->query('SELECT DATABASE()')->fetchColumn());
    }

    protected function tearDown(): void
    {
        $this->app?->stop();
        $this->app = null;
    }
}
