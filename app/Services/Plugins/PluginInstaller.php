<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Services\Filesystem\DirectoryMove;
use App\Services\Security\Audit;
use App\Services\Settings\TypedSettings;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Установка плагина из ZIP-архива.
 *
 * Формат тот же, что у тем: одна корневая папка с манифестом внутри —
 * `myplugin/plugin.json`. Пути в архиве проверяются на выход за пределы папки,
 * размер и число файлов ограничены, поверх существующего плагина установка
 * не идёт (иначе чужой код молча заменит работающий).
 */
final class PluginInstaller
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_FILES = 2000;
    public const MAX_UNPACKED_BYTES = 60 * 1024 * 1024;

    public function __construct(
        private readonly string $pluginsPath,
        private readonly TypedSettings $settings,
        private readonly ?Audit $audit = null,
    ) {
    }

    /**
     * @return array{status:string,error?:string,slug?:string,name?:string,version?:string,signed?:bool}
     */
    public function install(string $zipPath): array
    {
        if (!class_exists(ZipArchive::class)) {
            return ['status' => 'error', 'error' => 'admin.plugin_zip_missing'];
        }

        if (!is_file($zipPath) || filesize($zipPath) === 0 || filesize($zipPath) > self::MAX_BYTES) {
            return ['status' => 'error', 'error' => 'admin.plugin_zip_too_big'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['status' => 'error', 'error' => 'admin.plugin_zip_bad'];
        }

        try {
            $layout = $this->inspect($zip);
            if (!isset($layout['slug'])) {
                return ['status' => 'error', 'error' => (string) ($layout['error'] ?? 'admin.plugin_zip_bad')];
            }

            $slug = $layout['slug'];
            $target = $this->pluginsPath . '/' . $slug;

            if (is_dir($target)) {
                return ['status' => 'error', 'error' => 'admin.plugin_exists'];
            }

            $tmp = $this->tempDir();
            if ($tmp === null || !$zip->extractTo($tmp)) {
                return ['status' => 'error', 'error' => 'admin.plugin_unpack_failed'];
            }

            $source = $tmp . '/' . $slug;
            $manifest = $this->readManifest($source . '/plugin.json');
            if ($manifest === null) {
                return ['status' => 'error', 'error' => 'admin.plugin_manifest_invalid'];
            }

            if (PluginManager::compatibilityError($manifest) !== null) {
                return ['status' => 'error', 'error' => 'admin.plugin_requires_unmet'];
            }

            // Подпись: битая подпись — отказ всегда, отсутствие — по настройке.
            $signature = PluginSignature::verify($source, $this->trustedKeys());
            $requireSignature = $this->requireSignature();

            if ($signature['status'] === 'bad') {
                return ['status' => 'error', 'error' => 'admin.plugin_signature_bad'];
            }

            if ($signature['status'] === 'unknown_key') {
                return ['status' => 'error', 'error' => 'admin.plugin_signature_unknown'];
            }

            if ($requireSignature && $signature['status'] !== 'ok') {
                return ['status' => 'error', 'error' => 'admin.plugin_signature_required'];
            }

            if (!is_dir($this->pluginsPath) && !@mkdir($this->pluginsPath, 0775, true) && !is_dir($this->pluginsPath)) {
                return ['status' => 'error', 'error' => 'admin.plugin_unpack_failed'];
            }

            if (!DirectoryMove::to($source, $target)) {
                return ['status' => 'error', 'error' => 'admin.plugin_unpack_failed'];
            }

            // Контрольные суммы на момент установки: по ним проверяется целостность.
            PluginLock::snapshot(dirname($this->pluginsPath), $slug, $target, trim((string) ($manifest['version'] ?? '')));

            // Менеджер кэширует найденные плагины на процесс: без сброса новый
            // плагин не появится в списке до следующего запроса.
            PluginManager::forgetDiscovered();

            $this->audit?->log('plugin.install', 'plugin', null, ['slug' => $slug]);

            $name = trim((string) ($manifest['name'] ?? $slug)) ?: $slug;

            return [
                'status' => 'ok',
                'slug' => $slug,
                'name' => $name,
                'version' => trim((string) ($manifest['version'] ?? '')),
                'signed' => $signature['status'] === 'ok',
            ];
        } finally {
            $zip->close();
            $this->cleanup();
        }
    }

    /** Нужна ли подпись: настройка `plugins.require_signature` (по умолчанию нет). */
    private function requireSignature(): bool
    {
        try {
            return $this->settings->flag('plugins.require_signature');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Доверенные публичные ключи издателей: `plugins.trusted_keys` в виде
     * JSON-объекта {отпечаток: PEM}.
     *
     * @return array<string, string>
     */
    private function trustedKeys(): array
    {
        try {
            $raw = $this->settings->string('plugins.trusted_keys');
        } catch (\Throwable) {
            // Установка вне запроса (юнит-тесты): ключей нет.
            return [];
        }
        $data = json_decode($raw, true);

        if (!is_array($data)) {
            return [];
        }

        $keys = [];
        foreach ($data as $id => $pem) {
            if (is_string($id) && is_string($pem) && $pem !== '') {
                $keys[$id] = $pem;
            }
        }

        return $keys;
    }

    /**
     * Удалить плагин с диска.
     *
     * Выключенность проверяет вызывающий код: установщик работает только
     * с файлами и не знает про настройки. Папка удаляется целиком, включая
     * статику и шаблоны настроек.
     *
     * @return array{status:string,error?:string}
     */
    public function delete(string $slug): array
    {
        if (!$this->validSlug($slug)) {
            return ['status' => 'error', 'error' => 'admin.plugin_bad_slug'];
        }

        $path = realpath($this->pluginsPath . '/' . $slug);
        $root = realpath($this->pluginsPath);

        if ($path === false || $root === false
            || !str_starts_with($path, $root . DIRECTORY_SEPARATOR)
            || !is_dir($path)) {
            return ['status' => 'error', 'error' => 'admin.plugin_not_found'];
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                if (!@rmdir($item->getPathname())) {
                    return ['status' => 'error', 'error' => 'admin.plugin_delete_failed'];
                }
            } elseif (!@unlink($item->getPathname())) {
                return ['status' => 'error', 'error' => 'admin.plugin_delete_failed'];
            }
        }

        if (!@rmdir($path)) {
            return ['status' => 'error', 'error' => 'admin.plugin_delete_failed'];
        }

        PluginLock::forget(dirname($this->pluginsPath), $slug);
        PluginManager::forgetDiscovered();
        $this->audit?->log('plugin.delete', 'plugin', null, ['slug' => $slug]);

        return ['status' => 'ok'];
    }

    /**
     * Проверка содержимого: одна корневая папка, безопасные пути, лимиты.
     *
     * @return array{slug:string}|array{error:string}
     */
    private function inspect(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0 || $zip->numFiles > self::MAX_FILES) {
            return ['error' => 'admin.plugin_zip_bad'];
        }

        $root = null;
        $totalBytes = 0;
        $manifestFound = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));

            if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
                || preg_match('#(^|/)\.\.(/|$)#', $name) !== 0) {
                return ['error' => 'admin.plugin_zip_bad'];
            }

            $stat = $zip->statIndex($i);
            $totalBytes += (int) ($stat['size'] ?? 0);
            if ($totalBytes > self::MAX_UNPACKED_BYTES) {
                return ['error' => 'admin.plugin_zip_too_big'];
            }

            $parts = explode('/', trim($name, '/'));
            $first = $parts[0] ?? '';

            if ($root === null) {
                $root = $first;
            } elseif ($root !== $first) {
                return ['error' => 'admin.plugin_zip_no_root'];
            }

            if (count($parts) === 2 && $parts[1] === 'plugin.json') {
                $manifestFound = true;
            }
        }

        if ($root === null || !$this->validSlug($root)) {
            return ['error' => 'admin.plugin_bad_slug'];
        }

        if (!$manifestFound) {
            return ['error' => 'admin.plugin_zip_no_manifest'];
        }

        return ['slug' => $root];
    }

    /** @return array<string, mixed>|null */
    private function readManifest(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }

        $raw = (string) file_get_contents($file);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    private function validSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{1,40}$/', $slug);
    }

    private function tempDir(): ?string
    {
        $base = dirname($this->pluginsPath) . '/storage/tmp';
        if (!is_dir($base) && !@mkdir($base, 0775, true) && !is_dir($base)) {
            return null;
        }

        $dir = $base . '/plugin-' . bin2hex(random_bytes(6));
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
            if (is_dir($dir)) {
                $items = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($items as $item) {
                    if ($item->isDir() && !$item->isLink()) {
                        @rmdir($item->getPathname());
                    } else {
                        @unlink($item->getPathname());
                    }
                }
                @rmdir($dir);
            }
        }

        self::$tempDirs = [];
    }
}
