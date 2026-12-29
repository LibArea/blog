<?php

declare(strict_types=1);

namespace App\Services\Backup\S3;

use RuntimeException;

/**
 * Минимальный клиент S3, совместимый с AWS S3 и основными S3-совместимыми
 * хранилищами (Yandex Object Storage, VK Cloud, SberCloud, Selectel, Mail.ru,
 * MinIO и т.д.).
 *
 * Реализован без внешних зависимостей: подпись запросов по AWS Signature V4,
 * обмен через cURL, разбор ответов через SimpleXML. Нужны только методы,
 * используемые бэкапами: загрузка объекта, список объектов и удаление.
 */
final class S3Client
{
    /** Таймаут на запрос, секунды. */
    private const TIMEOUT = 30;

    public function __construct(
        string $endpoint,
        private readonly string $region,
        private readonly string $bucket,
        private readonly string $accessKey,
        private readonly string $secretKey,
        string $prefix = '',
    ) {
        $this->endpoint = rtrim($endpoint, '/');
        $this->prefix = trim($prefix, '/');
        if ($this->prefix !== '') {
            $this->prefix .= '/';
        }
    }

    private string $endpoint;
    private string $prefix;

    /** Полный ключ объекта с учётом префикса. */
    public function key(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * Загрузить файл в хранилище как объект $name.
     *
     * @throws RuntimeException
     */
    public function put(string $name, string $filePath): void
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Файл для загрузки в S3 не найден: ' . $filePath);
        }

        [$fh, $size] = $this->openFile($filePath);
        try {
            $key = $this->key($name);
            $url = $this->objectUrl($key);
            $headers = [
                'host' => $this->host(),
                'content-type' => 'application/gzip',
                'x-amz-content-sha256' => (string) hash_file('sha256', $filePath),
            ];

            $signature = $this->sign('PUT', $url, $headers, $key);

            $ch = $this->initHandle('PUT', $url);
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => $this->headerList([$headers, $signature['headers']]),
                CURLOPT_INFILE => $fh,
                CURLOPT_INFILESIZE => $size,
                CURLOPT_UPLOAD => true,
            ]);

            $this->exec($ch, 'загрузить объект ' . $name);
        } finally {
            fclose($fh);
        }
    }

    /** Предохранитель от бесконечного продолжения списка. */
    private const LIST_MAX_PAGES = 10000;

    /**
     * Список объектов бэкапов (backup-*.tar.gz) в хранилище.
     *
     * ListObjectsV2 отдаёт не более 1000 ключей на страницу, поэтому читаем
     * все страницы по NextContinuationToken: ротация должна видеть полный
     * список. При сбое любой страницы список не возвращается вовсе — тогда
     * ротация не удаляет объекты.
     *
     * @return list<array{key:string,lastModified:int,size:int}>
     * @throws RuntimeException
     */
    public function list(): array
    {
        $result = [];
        $continuation = '';
        $seenTokens = [];
        $pages = 0;

        do {
            $params = [
                'list-type' => 2,
                'prefix' => $this->prefix,
            ];
            if ($continuation !== '') {
                $params['continuation-token'] = $continuation;
            }
            $url = $this->hostUrl($this->bucket . '?' . http_build_query($params));
            $headers = [
                'host' => $this->host(),
                'x-amz-content-sha256' => hash('sha256', ''),
            ];
            $signature = $this->sign('GET', $url, $headers, $this->key(''));

            $ch = $this->initHandle('GET', $url);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $this->headerList([$headers, $signature['headers']]));
            $body = $this->exec($ch, 'получить список объектов');

            $xml = simplexml_load_string($body);
            if ($xml === false) {
                throw new RuntimeException('Не удалось разобрать список объектов S3.');
            }

            foreach ($xml->Contents ?? [] as $content) {
                $key = (string) $content->Key;
                $relative = $this->prefix !== '' ? (string) substr($key, strlen($this->prefix)) : $key;
                if (!str_starts_with($key, $this->prefix)
                    || $relative === ''
                    || str_contains($relative, '/')
                    || !str_starts_with($relative, 'backup-')
                    || !str_ends_with($relative, '.tar.gz')
                ) {
                    continue;
                }

                $result[] = [
                    'key' => $key,
                    'lastModified' => strtotime((string) $content->LastModified) ?: 0,
                    'size' => (int) $content->Size,
                ];
            }

            $pages++;
            $isTruncated = strtolower(trim((string) ($xml->IsTruncated ?? ''))) === 'true';
            $next = trim((string) ($xml->NextContinuationToken ?? ''));
            if (!$isTruncated) {
                break;
            }
            if ($next === '') {
                throw new RuntimeException('S3 сообщил о продолжении списка, но не вернул NextContinuationToken.');
            }
            if (isset($seenTokens[$next])) {
                throw new RuntimeException('S3 вернул повторяющийся токен продолжения списка.');
            }
            if ($pages >= self::LIST_MAX_PAGES) {
                throw new RuntimeException('S3 вернул слишком много страниц списка объектов.');
            }
            $seenTokens[$next] = true;
            $continuation = $next;
        } while (true);

        // XML-элемент Contents может вернуться как единый узел без итерации.
        return $result;
    }

    /** Удалить объект по имени внутри префикса. @throws RuntimeException */
    public function delete(string $name): void
    {
        $this->deleteKey($this->key($name));
    }

    /** Удалить объект по точному полному ключу. @throws RuntimeException */
    public function deleteKey(string $key): void
    {
        if ($key === '' || !str_starts_with($key, $this->prefix)) {
            throw new RuntimeException('Ключ S3 вне настроенного префикса: ' . $key);
        }

        $url = $this->objectUrl($key);
        $headers = [
            'host' => $this->host(),
            'x-amz-content-sha256' => hash('sha256', ''),
        ];
        $signature = $this->sign('DELETE', $url, $headers, $key);

        $ch = $this->initHandle('DELETE', $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $this->headerList([$headers, $signature['headers']]));
        $this->exec($ch, 'удалить объект ' . $key);
    }

    /** Проверить подключение: запрос списка без ошибок. @throws RuntimeException */
    public function ping(): void
    {
        $this->list();
    }

    /** Открыть файл на чтение и вернуть [ресурс, размер].
     * @return array{0: resource, 1: int}
     */
    private function openFile(string $filePath): array
    {
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Не удалось открыть файл для загрузки в S3: ' . $filePath);
        }

        return [$fh, (int) filesize($filePath)];
    }

    /** Владелец endpoint без схемы и порта. */
    private function host(): string
    {
        $host = (string) parse_url($this->endpoint, PHP_URL_HOST);
        if ($host === '') {
            throw new RuntimeException('Некорректный S3 endpoint: ' . $this->endpoint);
        }

        return $host;
    }

    /** URL для виртуально-хостируемой раскладки bucket. */
    private function objectUrl(string $key): string
    {
        $encoded = implode('/', array_map('rawurlencode', explode('/', $key)));

        return $this->hostUrl($this->bucket . '/' . $encoded);
    }

    /** Базовый URL хранилища + путь. */
    private function hostUrl(string $path): string
    {
        return $this->endpoint . '/' . ltrim($path, '/');
    }

    /** Создать cURL-дескриптор с общими опциями. */
    private function initHandle(string $method, string $url): \CurlHandle
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Не удалось инициализировать cURL для S3.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
        ]);

        return $ch;
    }

    /** Выполнить запрос и вернуть тело; при ошибке — RuntimeExcepption. */
    private function exec(\CurlHandle $ch, string $operation): string
    {
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status < 200 || $status >= 300 || $error !== '') {
            $detail = $error !== '' ? $error : 'HTTP ' . $status;
            // Из тела берём код ошибки S3.
            if (is_string($body) && $body !== '') {
                $xml = @simplexml_load_string($body);
                if ($xml !== false && isset($xml->Code)) {
                    $code = (string) $xml->Code;
                    $message = trim((string) ($xml->Message ?? ''));
                    $detail .= $message !== '' ? '(' . $code . ': ' . $message . ')' : '(' . $code . ')';
                }
            }

            throw new RuntimeException('Не удалось ' . $operation . ': ' . $detail);
        }

        return (string) $body;
    }

    /** Собрать список заголовков из ассоциативных массивов.
     * @param array<int, array<string, string>> $sets
     * @return list<string>
     */
    private function headerList(array $sets): array
    {
        $headers = [];
        foreach ($sets as $set) {
            foreach ($set as $name => $value) {
                $headers[] = $name . ': ' . $value;
            }
        }

        return $headers;
    }

    /**
     * Подписать запрос по AWS Signature V4.
     *
     * @param array<string,string> $headers канонические заголовки (без host, он
     *                                       добавляется автоматически)
     * @return array{headers: array<string,string>}
     */
    private function sign(string $method, string $url, array $headers, string $key): array
    {
        $now = gmdate('Ymd\THis\Z');
        $shortDate = gmdate('Ymd');

        $uri = $this->canonicalUri($url);
        $query = $this->canonicalQuery($url);
        $host = $headers['host'] ?? $this->host();

        // В подписываемые заголовки обязательно входит x-amz-date.
        $canonicalHeaders = ['host' => $host, 'x-amz-date' => $now] + $headers;
        ksort($canonicalHeaders);
        $signedHeaders = implode(';', array_keys($canonicalHeaders));
        $headerString = '';
        foreach ($canonicalHeaders as $name => $value) {
            $headerString .= $name . ':' . trim($value) . "\n";
        }

        $payloadHash = $headers['x-amz-content-sha256'] ?? hash('sha256', '');
        $canonicalRequest = implode("\n", [
            $method,
            $uri,
            $query,
            $headerString,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = $shortDate . '/' . $this->region . '/s3/aws4_request';
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $now,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signingKey = $this->deriveSigningKey($shortDate, $this->region, 's3');
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $auth = 'AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $scope
            . ',SignedHeaders=' . $signedHeaders
            . ',Signature=' . $signature;

        return [
            'headers' => [
                'Authorization' => $auth,
                'x-amz-date' => $now,
            ],
        ];
    }

    /** Канонический URI (без query). */
    private function canonicalUri(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $path = rawurldecode($path);

        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** Каноничный query-string (сортировка по ключу). */
    private function canonicalQuery(string $url): string
    {
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');
        if ($query === '') {
            return '';
        }

        parse_str($query, $params);
        ksort($params);
        $parts = [];
        foreach ($params as $k => $v) {
            $value = is_array($v) ? implode(',', array_map('strval', $v)) : (string) $v;
            $parts[] = rawurlencode((string) $k) . '=' . rawurlencode($value);
        }

        return implode('&', $parts);
    }

    /** Производный ключ подписи по алгоритму AWS SigV4. */
    private function deriveSigningKey(string $shortDate, string $region, string $service): string
    {
        $dateKey = hash_hmac('sha256', $shortDate, 'AWS4' . $this->secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', $service, $regionKey, true);

        return hash_hmac('sha256', 'aws4_request', $serviceKey, true);
    }
}
