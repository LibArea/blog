<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Integration/Support/TestApp.php';

/**
 * Настройки тестовой БД и ограничение времени запуска установщика.
 */
final class TestAppTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach ($this->envNames() as $name) {
            $this->savedEnv[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testDatabaseEnvRequiresExplicitTestDbHost(): void
    {
        foreach ($this->envNames() as $name) {
            putenv($name);
        }

        $env = TestApp::databaseEnv();

        $this->assertSame([
            'DB_HOST' => '',
            'DB_PORT' => '3306',
            'DB_USER' => 'root',
            'DB_PASS' => '',
        ], $env);
        $this->assertFalse(TestApp::databaseAvailable($env));
    }

    public function testDatabaseEnvUsesOnlyTestDbVariables(): void
    {
        putenv('TEST_DB_HOST=db.example');
        putenv('TEST_DB_PORT=3307');
        putenv('TEST_DB_USER=tester');
        putenv('TEST_DB_PASS=secret');

        $this->assertSame([
            'DB_HOST' => 'db.example',
            'DB_PORT' => '3307',
            'DB_USER' => 'tester',
            'DB_PASS' => 'secret',
        ], TestApp::databaseEnv());
    }

    public function testRunReturnsProcessOutput(): void
    {
        $this->withTempDir(function (string $dir): void {
            $app = $this->makeApp($dir);

            $output = $this->runProcess($app, [PHP_BINARY, '-r', 'echo "ok";'], 5);

            $this->assertSame('ok', $output);
        });
    }

    public function testRunTerminatesProcessAfterTimeout(): void
    {
        $this->withTempDir(function (string $dir): void {
            $app = $this->makeApp($dir);

            $started = microtime(true);

            try {
                $this->runProcess($app, [PHP_BINARY, '-r', 'sleep(5);'], 1);
                $this->fail('Ожидалось исключение по таймауту.');
            } catch (RuntimeException $e) {
                $elapsed = microtime(true) - $started;

                $this->assertStringContainsString('не завершился за 1 с', $e->getMessage());
                $this->assertLessThan(4.0, $elapsed, 'Процесс должен быть остановлен по таймауту.');
            }
        });
    }

    public function testRunUsesStandDatabaseEnvironment(): void
    {
        $this->withTempDir(function (string $dir): void {
            $app = $this->makeApp($dir, [
                'DB_HOST' => 'db.example',
                'DB_PORT' => '3307',
                'DB_USER' => 'tester',
                'DB_PASS' => 'secret',
            ], 'myblog_stand_123');

            $output = $this->runProcess(
                $app,
                [PHP_BINARY, '-r', 'echo getenv("DB_NAME") . "|" . getenv("DB_HOST") . "|" . getenv("DB_PORT") . "|" . getenv("DB_USER");'],
                5
            );

            $this->assertSame('myblog_stand_123|db.example|3307|tester', $output);
        });
    }

    public function testRunHandlesLargeOutputWithoutTimeout(): void
    {
        $this->withTempDir(function (string $dir): void {
            $app = $this->makeApp($dir);

            $output = $this->runProcess(
                $app,
                [PHP_BINARY, '-r', 'echo str_repeat("x", 200000);'],
                5
            );

            $this->assertSame(200000, strlen($output));
        });
    }

    public function testDefaultInstallTimeoutIsAdequate(): void
    {
        $constant = (new ReflectionClass(TestApp::class))->getReflectionConstant('RUN_TIMEOUT_SECONDS');
        $this->assertNotFalse($constant);
        $this->assertGreaterThanOrEqual(300, (int) $constant->getValue());
    }

    public function testTemplatePathIsStableForSameTestDatabase(): void
    {
        $method = new ReflectionMethod(TestApp::class, 'templatePath');
        $method->setAccessible(true);
        $env = [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_USER' => 'root',
            'DB_PASS' => '',
        ];
        $other = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '3307', 'DB_USER' => 'root', 'DB_PASS' => ''];

        $first = (string) $method->invoke(null, $env);

        $this->assertSame($first, (string) $method->invoke(null, $env));
        $this->assertNotSame($first, (string) $method->invoke(null, $other));
        $this->assertStringStartsWith(sys_get_temp_dir() . '/myblog-it-template-', $first);
    }

    public function testRemoveTreeDeletesReadOnlyFiles(): void
    {
        $dir = sys_get_temp_dir() . '/myblog-testapp-ro-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($dir, 0775, true));
        $file = $dir . '/installed.lock';
        $this->assertNotFalse(file_put_contents($file, '{}'));
        @chmod($file, 0444);

        $method = new ReflectionMethod(TestApp::class, 'removeTree');
        $method->setAccessible(true);
        $method->invoke(null, $dir);

        $this->assertDirectoryDoesNotExist($dir);
    }

    /** @return list<string> */
    private function envNames(): array
    {
        return ['TEST_DB_HOST', 'TEST_DB_PORT', 'TEST_DB_USER', 'TEST_DB_PASS', 'TEST_APP_RUN_TIMEOUT'];
    }

    /**
     * @param array<string, string> $env
     */
    private function makeApp(
        string $dir,
        array $env = [
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_USER' => 'root',
            'DB_PASS' => '',
        ],
        string $db = 'myblog_test'
    ): TestApp {
        $class = new ReflectionClass(TestApp::class);
        $app = $class->newInstanceWithoutConstructor();
        $app->dir = $dir;
        $app->db = $db;

        $property = $class->getProperty('env');
        $property->setAccessible(true);
        $property->setValue($app, $env);

        return $app;
    }

    /**
     * @param array<int, string> $command
     */
    private function runProcess(TestApp $app, array $command, int $timeoutSeconds): string
    {
        $method = new ReflectionMethod(TestApp::class, 'run');
        $method->setAccessible(true);

        return (string) $method->invoke($app, $command, $timeoutSeconds);
    }

    /**
     * @param callable(string): void $callback
     */
    private function withTempDir(callable $callback): void
    {
        $dir = sys_get_temp_dir() . '/myblog-testapp-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($dir, 0775, true));

        try {
            $callback($dir);
        } finally {
            @rmdir($dir);
        }
    }
}
