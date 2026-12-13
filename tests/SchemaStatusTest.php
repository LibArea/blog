<?php

declare(strict_types=1);

use App\Services\System\SchemaStatus;
use PHPUnit\Framework\TestCase;

/**
 * Сверка файлов миграций HLEB с применёнными.
 *
 * Формат имени: Migration_<версия>_<имя>.php; таблица `migrations` хранит label.
 */
final class SchemaStatusTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gigatool/schema-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
    }

    private function migration(string $name, string $version): void
    {
        file_put_contents($this->dir . '/Migration_' . $version . '_' . $name . '.php', "<?php\n");
    }

    public function testScanReadsVersionAndNameInOrder(): void
    {
        $this->migration('create_schema', '20261207140000');
        $this->migration('add_revision_reason', '20261208090000');
        file_put_contents($this->dir . '/README.md', 'not a migration');

        $files = SchemaStatus::scan($this->dir);

        $this->assertCount(2, $files);
        $this->assertSame(20261207140000, $files[0]['version']);
        $this->assertSame('create_schema', $files[0]['name']);
        $this->assertSame('Migration_20261207140000_create_schema.php', $files[0]['file']);
        $this->assertSame(20261208090000, $files[1]['version']);
    }

    public function testCompareKeepsOnlyPending(): void
    {
        $files = [
            ['version' => 1, 'name' => 'one', 'file' => 'Migration_1_one.php'],
            ['version' => 2, 'name' => 'two', 'file' => 'Migration_2_two.php'],
            ['version' => 3, 'name' => 'three', 'file' => 'Migration_3_three.php'],
        ];

        $pending = SchemaStatus::compare($files, [1, 3]);

        $this->assertCount(1, $pending);
        $this->assertSame(2, $pending[0]['version']);
    }

    public function testCompareAllAppliedReturnsEmpty(): void
    {
        $files = [
            ['version' => 10, 'name' => 'ten', 'file' => 'Migration_10_ten.php'],
        ];

        $this->assertSame([], SchemaStatus::compare($files, [10]));
    }

    public function testCompareAllPendingWhenNothingApplied(): void
    {
        $files = [
            ['version' => 10, 'name' => 'ten', 'file' => 'Migration_10_ten.php'],
            ['version' => 20, 'name' => 'twenty', 'file' => 'Migration_20_twenty.php'],
        ];

        $this->assertCount(2, SchemaStatus::compare($files, []));
    }

    public function testBrokenNamesAreSkipped(): void
    {
        file_put_contents($this->dir . '/Migration_bad_name.php', "<?php\n");
        file_put_contents($this->dir . '/Migration_1.php', "<?php\n");
        $this->migration('ok', '20260101000000');

        $files = SchemaStatus::scan($this->dir);

        $this->assertCount(1, $files);
        $this->assertSame('ok', $files[0]['name']);
    }
}
