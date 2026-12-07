<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Bootstrap\Env;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Миграции плагина: plugins/{slug}/migrations/*.php через Phinx.
 *
 * Выполняются при включении плагина. У каждого плагина своя таблица
 * учёта версий `phinxlog_plugin_{slug}`, чтобы миграции разных плагинов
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

        $autoload = $this->root . '/vendor/autoload.php';
        if (!is_file($autoload)) {
            return ['ok' => false, 'output' => 'Не найден vendor/autoload.php', 'ran' => false];
        }

        require_once $autoload;

        Env::load($this->root . '/.env');

        $table = 'phinxlog_plugin_' . preg_replace('/[^a-z0-9_]/i', '_', $slug);

        try {
            $config = new \Phinx\Config\Config([
                'paths' => [
                    'migrations' => $migrations,
                    'seeds' => dirname($migrations) . '/seeds',
                ],
                'environments' => [
                    'default_migration_table' => $table,
                    'default_environment' => 'plugin',
                    'plugin' => [
                        'adapter' => 'mysql',
                        'host' => (string) (getenv('DB_HOST') ?: 'localhost'),
                        'port' => (int) (getenv('DB_PORT') ?: 3306),
                        'name' => (string) (getenv('DB_NAME') ?: ''),
                        'user' => (string) (getenv('DB_USER') ?: ''),
                        'pass' => (string) (getenv('DB_PASS') === false ? '' : getenv('DB_PASS')),
                        'charset' => 'utf8mb4',
                        'collation' => 'utf8mb4_unicode_ci',
                    ],
                ],
            ]);

            $output = new BufferedOutput();
            $manager = new \Phinx\Migration\Manager($config, new StringInput(''), $output);
            $manager->migrate('plugin');

            return ['ok' => true, 'output' => trim($output->fetch()), 'ran' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'output' => $e->getMessage(), 'ran' => false];
        }
    }
}
