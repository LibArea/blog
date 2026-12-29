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
        file_put_contents(
            $this->root . '/plugins/demo/migrations/Migration_20260101000000_demo.php',
            "<?php\n"
        );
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
