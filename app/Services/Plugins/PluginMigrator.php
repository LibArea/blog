<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Bootstrap\Env;
use App\Models\HlebMigrationAdapter;
use PDO;
use Throwable;

/**
 * Миграции плагина: plugins/{slug}/migrations/*.php через phphleb/migration
 * (за контрактом App\Contracts\MigrationRunner).
 *
 * Выполняются при включении плагина. У каждого плагина своя таблица
 * учёта версий `migrations_plugin_{slug}`, чтобы миграции разных плагинов
 * не путались между собой и с миграциями ядра.
 */
final class PluginMigrator
{
    public function __construct(private readonly string $root)
    {
    }

    /**
     * Применить миграции плагина, если они есть.
     *
     * @return array{ok:bool,output:string,ran:bool}
     */
    public function run(string $slug, string $dir): array
    {
        $migrations = rtrim($dir, '/\\') . '/migrations';

        if (!is_dir($migrations)) {
            return ['ok' => true, 'output' => '', 'ran' => false];
        }

        $collision = self::collision($slug, $this->root);
        if ($collision !== null) {
            return [
                'ok' => false,
                'output' => 'журнал миграций уже используется плагином ' . $collision,
                'ran' => false,
            ];
        }

        $autoload = $this->root . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            return ['ok' => false, 'output' => 'Не найден vendor/autoload.php', 'ran' => false];
        }

        require_once $autoload;

        Env::load($this->root . '/.env');

        $table = self::migrationTable($slug);

        try {
            $pdo = new PDO(
                'mysql:host=' . (getenv('DB_HOST') ?: 'localhost')
                . ';port=' . (int) (getenv('DB_PORT') ?: 3306)
                . ';dbname=' . (string) (getenv('DB_NAME') ?: '')
                . ';charset=utf8mb4',
                (string) (getenv('DB_USER') ?: ''),
                (string) (getenv('DB_PASS') === false ? '' : getenv('DB_PASS')),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );

            $applied = (new HlebMigrationAdapter())->run($pdo, $migrations, $table);
            (new \App\Services\System\LegacyDataMigrator($pdo))->importSeriesMeta();

            return ['ok' => true, 'output' => implode(', ', $applied), 'ran' => $applied !== []];
        } catch (Throwable $e) {
            return ['ok' => false, 'output' => $e->getMessage(), 'ran' => false];
        }
    }

    /** Имя таблицы журнала миграций плагина (единое для активации и CLI). */
    public static function migrationTable(string $slug): string
    {
        return 'migrations_plugin_' . preg_replace('/[^a-z0-9_]/i', '_', $slug);
    }

    /** Другой плагин на диске, претендующий на тот же журнал миграций. */
    public static function collision(string $slug, string $root): ?string
    {
        $table = self::migrationTable($slug);
        foreach (glob(rtrim($root, '/\\') . '/plugins/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $other = basename($dir);
            if ($other !== $slug && self::migrationTable($other) === $table) {
                return $other;
            }
        }

        return null;
    }
}
