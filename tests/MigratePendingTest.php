<?php

declare(strict_types=1);

use App\Commands\Migrate;
use PHPUnit\Framework\TestCase;

/**
 * Команда migrate должна видеть неприменённые миграции плагинов,
 * чтобы создавать страховочную копию и при миграции только плагина.
 */
final class MigratePendingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/migrate-pending-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/plugins/demo/migrations', 0775, true);
        mkdir($this->root . '/db/migrations', 0775, true);
        file_put_contents(
            $this->root . '/plugins/demo/migrations/Migration_20260101000000_demo.php',
            "<?php\n"
        );
        file_put_contents($this->root . '/db/migrations/Migration_20261228180000_core.php', "<?php\n");
        file_put_contents($this->root . '/db/migrations/Migration_20261228190000_next.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testPendingCoreMigrationIsDetected(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE `migrations` (`label` bigint)');
        $pdo->exec('INSERT INTO `migrations` (`label`) VALUES (20261228180000)');

        $pending = Migrate::pendingCoreLabels($this->root, $pdo);

        $this->assertSame(['20261228190000'], $pending);
    }

    public function testAppliedCoreMigrationsAreNotPending(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE `migrations` (`label` bigint)');
        $pdo->exec('INSERT INTO `migrations` (`label`) VALUES (20261228180000), (20261228190000)');

        $this->assertSame([], Migrate::pendingCoreLabels($this->root, $pdo));
    }

    public function testPendingCoreMigrationsWithoutTableReturnsAllFiles(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $this->assertSame(
            ['20261228180000', '20261228190000'],
            Migrate::pendingCoreLabels($this->root, $pdo)
        );
    }

    public function testPendingPluginMigrationIsDetectedWithoutTable(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $pending = Migrate::pendingPluginLabels($this->root, $pdo);

        $this->assertSame(['demo:20260101000000'], $pending);
    }

    public function testAppliedPluginMigrationIsNotPending(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE `migrations_plugin_demo` (`label` varchar(255))');
        $pdo->exec("INSERT INTO `migrations_plugin_demo` (`label`) VALUES ('20260101000000')");

        $this->assertSame([], Migrate::pendingPluginLabels($this->root, $pdo));
    }
}
