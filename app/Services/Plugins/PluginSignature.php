<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Подпись содержимого плагина (OpenSSL, SHA-256 + RSA).
 *
 * Подписывается не ZIP целиком, а канонический список «путь: sha256» всех
 * файлов плагина. Подпись лежит внутри архива в `plugin.sig`, поэтому один
 * файл установки остаётся одним, а подмена любого файла ломает проверку.
 *
 * Это проверка целостности от известного издателя, а не доверие к коду:
 * ключ издателя должен быть добавлен администратором в `plugins.trusted_keys`.
 */
final class PluginSignature
{
    public const FILE = 'plugin.sig';

    /** Канонический текст для подписи: версия, затем отсортированные хеши. */
    public static function canonical(string $dir): string
    {
        $lines = [];

        foreach (self::hashes($dir) as $path => $hash) {
            if ($path === self::FILE) {
                continue;
            }

            $lines[] = $path . ':' . $hash;
        }

        return "plugin-signature-v1\n" . implode("\n", $lines) . "\n";
    }

    /**
     * Подписать каталог плагина приватным ключом (PEM).
     *
     * @return array{key_id:string,file:string}
     */
    public static function sign(string $dir, string $privateKeyPem): array
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        if ($key === false) {
            throw new \RuntimeException('приватный ключ не читается');
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['key'])) {
            throw new \RuntimeException('не удалось получить публичный ключ');
        }

        $signature = '';
        if (!openssl_sign(self::canonical($dir), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('не удалось подписать файлы плагина');
        }

        $keyId = self::fingerprint((string) $details['key']);
        $payload = [
            'version' => 1,
            'algorithm' => 'openssl-sha256-rsa',
            'key_id' => $keyId,
            'signature' => base64_encode($signature),
        ];

        $path = rtrim($dir, '/\\') . '/' . self::FILE;
        file_put_contents(
            $path,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n"
        );

        return ['key_id' => $keyId, 'file' => $path];
    }

    /**
     * Проверить подпись каталога.
     *
     * @param array<string, string> $trustedKeys key_id => публичный ключ PEM
     * @return array{status:string,key_id:string}
     *         status: ok | unsigned | unknown_key | bad
     */
    public static function verify(string $dir, array $trustedKeys): array
    {
        $file = rtrim($dir, '/\\') . '/' . self::FILE;

        if (!is_file($file)) {
            return ['status' => 'unsigned', 'key_id' => ''];
        }

        $payload = json_decode((string) file_get_contents($file), true);
        if (!is_array($payload) || (int) ($payload['version'] ?? 0) !== 1) {
            return ['status' => 'bad', 'key_id' => ''];
        }

        $keyId = (string) ($payload['key_id'] ?? '');
        $signature = base64_decode((string) ($payload['signature'] ?? ''), true);
        $publicKey = $trustedKeys[$keyId] ?? '';

        if ($keyId === '' || $signature === false || $signature === '') {
            return ['status' => 'bad', 'key_id' => $keyId];
        }

        if ($publicKey === '') {
            return ['status' => 'unknown_key', 'key_id' => $keyId];
        }

        $key = openssl_pkey_get_public($publicKey);
        if ($key === false) {
            return ['status' => 'unknown_key', 'key_id' => $keyId];
        }

        $valid = openssl_verify(self::canonical($dir), $signature, $key, OPENSSL_ALGO_SHA256) === 1;

        return ['status' => $valid ? 'ok' : 'bad', 'key_id' => $keyId];
    }

    /**
     * Отпечаток публичного ключа: `sha256:` + base64 от DER.
     */
    public static function fingerprint(string $publicKeyPem): string
    {
        $key = openssl_pkey_get_public($publicKeyPem);
        if ($key === false) {
            return '';
        }

        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['rsa']['n'])) {
            return '';
        }

        return 'sha256:' . base64_encode(hash('sha256', (string) $details['key'], true));
    }

    /**
     * Создать пару ключей. На Windows/в XAMPP OpenSSL без явного конфига
     * не работает, поэтому путь ищется автоматически.
     *
     * @return array{private:string,public:string}
     */
    public static function generateKeyPair(int $bits = 3072): array
    {
        $options = [
            'private_key_bits' => $bits,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        $config = self::opensslConfig();
        if ($config !== null) {
            $options['config'] = $config;
        }

        $key = openssl_pkey_new($options);
        if ($key === false) {
            throw new \RuntimeException('openssl не создал ключ: ' . (string) openssl_error_string());
        }

        $private = '';
        if (!openssl_pkey_export($key, $private, null, $options)) {
            throw new \RuntimeException('не удалось экспортировать приватный ключ');
        }

        $details = openssl_pkey_get_details($key);
        $public = is_array($details) ? (string) ($details['key'] ?? '') : '';

        if ($public === '') {
            throw new \RuntimeException('не удалось получить публичный ключ');
        }

        return ['private' => $private, 'public' => $public];
    }

    /** Путь к openssl.cnf, если он есть в системе. */
    private static function opensslConfig(): ?string
    {
        foreach ([
            (string) getenv('OPENSSL_CONF'),
            'D:/xampp/php/extras/ssl/openssl.cnf',
            'D:/xampp/apache/conf/openssl.cnf',
            '/etc/ssl/openssl.cnf',
            '/usr/lib/ssl/openssl.cnf',
            '/etc/pki/tls/openssl.cnf',
        ] as $path) {
            if ($path !== '' && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return array<string, string> относительный путь => sha256 */
    private static function hashes(string $dir): array
    {
        $result = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || !$file->isReadable()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));

            if (str_starts_with($relative, '.git/') || str_contains($relative, '/.git/')) {
                continue;
            }

            $result[$relative] = (string) hash_file('sha256', $file->getPathname());
        }

        ksort($result);

        return $result;
    }
}
