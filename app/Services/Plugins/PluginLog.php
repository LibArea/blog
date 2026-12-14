<?php

declare(strict_types=1);

namespace App\Services\Plugins;

/**
 * Журнал плагинов: ошибки для админки и строка в `storage/logs/plugins.log`.
 */
final class PluginLog
{
    /** @var array<int, string> */
    private array $errors = [];

    public function __construct(private readonly string $file)
    {
    }

    public static function defaultFile(): string
    {
        return dirname(__DIR__, 3) . '/storage/logs/plugins.log';
    }

    /** Записать ошибку в админку и в лог. */
    public function error(string $slug, string $message): void
    {
        $this->errors[] = sprintf('%s: %s', $slug, $message);
        $this->write($slug, $message);
    }

    /** Записать событие плагина в лог. */
    public function log(string $slug, string $message): void
    {
        $this->write($slug, $message);
    }

    /**
     * Ошибки загрузки (для отладки/админки).
     *
     * @return array<int, string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    private function write(string $slug, string $message): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents(
            $this->file,
            sprintf("[%s] %s: %s\n", date('Y-m-d H:i:s'), $slug, $message),
            FILE_APPEND | LOCK_EX
        );
    }
}
