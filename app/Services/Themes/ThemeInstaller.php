<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Services\Filesystem\DirectoryMove;
use App\Services\Security\Audit;
use ZipArchive;

/**
 * Установка темы из ZIP-архива и удаление установленной темы.
 *
 * Архив должен содержать папку темы с `theme.json` внутри: `mytheme/theme.json`.
 * Пути проверяются на выход за пределы папки, размер и число файлов ограничены.
 */
final class ThemeInstaller
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_FILES = 2000;
    public const MAX_UNPACKED_BYTES = 60 * 1024 * 1024;

    public function __construct(
        private readonly ThemeManager $themes,
        private readonly ?Audit $audit = null,
    ) {
    }

    /**
     * @return array{status: string, error?: string, slug?: string}
     */
    public function install(string $zipPath): array
    {
        if (!class_exists(ZipArchive::class)) {
            return ['status' => 'error', 'error' => 'admin.theme_zip_missing'];
        }

        if (!is_file($zipPath) || filesize($zipPath) === 0 || filesize($zipPath) > self::MAX_BYTES) {
            return ['status' => 'error', 'error' => 'admin.theme_zip_too_big'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['status' => 'error', 'error' => 'admin.theme_zip_bad'];
        }

        try {
            $layout = $this->inspect($zip);
            if (!isset($layout['slug'])) {
                return ['status' => 'error', 'error' => (string) ($layout['error'] ?? 'admin.theme_zip_bad')];
            }

            $slug = $layout['slug'];
            $target = $this->themes->path($slug);

            if ($slug === ThemeManager::BASE || is_dir($target)) {
                return ['status' => 'error', 'error' => 'admin.theme_exists'];
            }

            $tmp = $this->tempDir();
            if ($tmp === null || !$zip->extractTo($tmp)) {
                return ['status' => 'error', 'error' => 'admin.theme_unpack_failed'];
            }

            $source = $tmp . '/' . $slug;
            if (!is_file($source . '/theme.json')) {
                return ['status' => 'error', 'error' => 'admin.theme_zip_no_manifest'];
            }

            if (!DirectoryMove::to($source, $target)) {
                return ['status' => 'error', 'error' => 'admin.theme_unpack_failed'];
            }

            $this->audit?->log('theme.install', 'theme', null, ['slug' => $slug]);

            return ['status' => 'ok', 'slug' => $slug];
        } finally {
            $zip->close();
            $this->cleanup();
        }
    }

    /**
     * @return array{status: string, error?: string}
     */
    public function delete(string $slug): array
    {
        if (!$this->validSlug($slug)) {
            return ['status' => 'error', 'error' => 'admin.theme_bad_slug'];
        }

        if ($slug === ThemeManager::BASE) {
            return ['status' => 'error', 'error' => 'admin.theme_delete_base'];
        }

        if ($this->themes->active() === $slug) {
            return ['status' => 'error', 'error' => 'admin.theme_delete_active'];
        }

        if ($this->themes->childrenOf($slug) !== []) {
            return ['status' => 'error', 'error' => 'admin.theme_delete_parent'];
        }

        $path = realpath($this->themes->path($slug));
        $root = realpath($this->themes->themesPath());

        if ($path === false || $root === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_dir($path)) {
            return ['status' => 'error', 'error' => 'admin.theme_bad_slug'];
        }

        if (!$this->removeDirectory($path)) {
            return ['status' => 'error', 'error' => 'admin.theme_delete_failed'];
        }

        $this->audit?->log('theme.delete', 'theme', null, ['slug' => $slug]);

        return ['status' => 'ok'];
    }

    /**
     * Проверка содержимого архива: одна корневая папка с theme.json, без опасных путей.
     *
     * @return array{slug: string}|array{error: string}
     */
    private function inspect(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0 || $zip->numFiles > self::MAX_FILES) {
            return ['error' => 'admin.theme_zip_bad'];
        }

        $root = null;
        $totalBytes = 0;
        $manifestFound = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $name = str_replace('\\', '/', $name);

            if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
                || preg_match('#(^|/)\.\.(/|$)#', $name) !== 0) {
                return ['error' => 'admin.theme_zip_bad'];
            }

            $stat = $zip->statIndex($i);
            $totalBytes += (int) ($stat['size'] ?? 0);
            if ($totalBytes > self::MAX_UNPACKED_BYTES) {
                return ['error' => 'admin.theme_zip_too_big'];
            }

            $parts = explode('/', trim($name, '/'));
            $first = $parts[0] ?? '';
            if ($root === null) {
                $root = $first;
            } elseif ($root !== $first) {
                // Всё должно лежать в одной корневой папке.
                return ['error' => 'admin.theme_zip_no_root'];
            }

            if (count($parts) === 2 && $parts[1] === 'theme.json') {
                $manifestFound = true;
            }
        }

        if ($root === null || !$this->validSlug($root)) {
            return ['error' => 'admin.theme_bad_slug'];
        }

        if (!$manifestFound) {
            return ['error' => 'admin.theme_zip_no_manifest'];
        }

        return ['slug' => $root];
    }

    private function validSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{1,40}$/', $slug);
    }

    private function tempDir(): ?string
    {
        $base = dirname(__DIR__, 3) . '/storage/tmp';
        if (!is_dir($base) && !@mkdir($base, 0775, true) && !is_dir($base)) {
            return null;
        }

        $dir = $base . '/theme-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }

        self::$tempDirs[] = $dir;

        return $dir;
    }

    /** @var array<int, string> */
    private static array $tempDirs = [];

    private function cleanup(): void
    {
        foreach (self::$tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        self::$tempDirs = [];
    }

    private function removeDirectory(string $dir): bool
    {
        if (!is_dir($dir)) {
            return true;
        }

        $items = scandir($dir);
        if ($items === false) {
            return false;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                if (!$this->removeDirectory($path)) {
                    return false;
                }
            } elseif (!@unlink($path)) {
                return false;
            }
        }

        return @rmdir($dir);
    }
}
