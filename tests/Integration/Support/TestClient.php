<?php

declare(strict_types=1);

/**
 * Минимальный HTTP-клиент с cookie для интеграционных тестов.
 */
final class TestClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly TestApp $app)
    {
    }

    /**
     * @param array<string, string> $data
     * @return array{status: int, body: string, location: string, headers: array<string, string>}
     */
    public function request(string $path, ?array $data = null, bool $follow = true): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->app->url($path);
        $attempts = 0;

        while (true) {
            $result = $this->single($url, $data);

            if (!$follow || $result['location'] === '' || $attempts >= 5) {
                return $result;
            }

            $url = str_starts_with($result['location'], 'http')
                ? $result['location']
                : 'http://127.0.0.1:' . $this->app->port . $result['location'];
            $data = null;
            $attempts++;
        }
    }

    public function get(string $path): array
    {
        return $this->request($path);
    }

    /**
     * @param array<string, string> $data
     */
    public function post(string $path, array $data): array
    {
        return $this->request($path, $data);
    }

    public function login(): void
    {
        if (!$this->loginAs($this->app->email, $this->app->password)) {
            throw new RuntimeException('Вход не удался');
        }
    }

    /** Вход под указанным пользователем песочницы. */
    public function loginAs(string $email, string $password): bool
    {
        // Встроенный сервер PHP однонитевой и стартует не сразу: при высокой
        // нагрузке теста первый запрос может не уложиться в таймаут (HTTP 0).
        // Пара повторов убирает случайные обрывы CI.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $page = $this->get('/login')['body'];
            $token = $this->csrf($page);

            $result = $this->request('/login', [
                'csrf' => $token,
                'email' => $email,
                'password' => $password,
            ], false);

            if ($result['status'] !== 302) {
                if ($attempt < 2) {
                    usleep(300000);
                }
                continue;
            }

            // Успешный вход ведёт в /account. Ошибка возвращает на /login,
            // а незавершённый двухфакторный вход — на /login/2fa: это не вход.
            $location = (string) strtok((string) ($result['location'] ?? ''), '?');
            if ($location !== '/account') {
                return false;
            }

            // Дополнительно убеждаемся, что сессия открыла нужный аккаунт.
            $account = $this->get('/account');
            $escapedEmail = htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            return $account['status'] === 200
                && str_contains($account['body'], 'action="/account/profile"')
                && str_contains($account['body'], 'value="' . $escapedEmail . '"');
        }

        return false;
    }

    /**
     * POST с файлами (multipart/form-data).
     *
     * @param array<string, string> $fields
     * @param array<string, array{name: string, content: string, type?: string}> $files
     * @return array{status: int, body: string, location: string, headers: array<string, string>}
     */
    public function postMultipart(string $path, array $fields, array $files): array
    {
        $boundary = '----mts' . bin2hex(random_bytes(8));
        $body = '';

        foreach ($fields as $name => $value) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n\r\n"
                . $value . "\r\n";
        }

        foreach ($files as $name => $file) {
            $body .= '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $file['name'] . '"' . "\r\n"
                . 'Content-Type: ' . ($file['type'] ?? 'application/octet-stream') . "\r\n\r\n"
                . $file['content'] . "\r\n";
        }

        $body .= '--' . $boundary . "--\r\n";

        return $this->single(
            $this->app->url($path),
            null,
            $body,
            'multipart/form-data; boundary=' . $boundary,
            ['X-Requested-With: XMLHttpRequest']
        );
    }

    /** Значение CSRF-cookie текущего клиента (его же заполняет JS в форме). */
    public function csrfCookie(): string
    {
        return (string)($this->cookies['mts_csrf'] ?? '');
    }
    public function csrf(string $html): string
    {
        preg_match('/name="csrf" value="([^"]+)"/', $html, $matches);

        return $matches[1] ?? '';
    }

    /**
     * @param array<string, string>|null $data
     * @return array{status: int, body: string, location: string, headers: array<string, string>}
     */
    private function single(
        string $url,
        ?array $data,
        ?string $rawBody = null,
        string $contentType = '',
        array $extraHeaders = []
    ): array {
        $headers = [
            'Accept: text/html,application/json',
            'Connection: close',
            'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
        ];

        foreach ($extraHeaders as $extraHeader) {
            $headers[] = $extraHeader;
        }

        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }

        $options = [
            'http' => [
                'method' => ($data === null && $rawBody === null) ? 'GET' : 'POST',
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 15,
            ],
        ];

        if ($rawBody !== null) {
            $options['http']['header'] .= "\r\nContent-Type: " . $contentType;
            $options['http']['content'] = $rawBody;
        } elseif ($data !== null) {
            $options['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
            $options['http']['content'] = http_build_query($data);
        }

        $body = @file_get_contents($url, false, stream_context_create($options));
        $responseHeaders = $http_response_header ?? [];

        $status = 0;
        $location = '';
        $collected = [];
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches)) {
                $status = (int) $matches[1];
                continue;
            }

            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }

            if (str_contains($header, ':')) {
                [$headerName, $headerValue] = explode(':', $header, 2);
                $collected[strtolower(trim($headerName))] = trim($headerValue);
            }

            if (stripos($header, 'Set-Cookie:') === 0) {
                $cookie = trim(substr($header, 11));
                $pair = explode(';', $cookie, 2)[0];
                if (str_contains($pair, '=')) {
                    [$name, $value] = explode('=', $pair, 2);
                    $this->cookies[trim($name)] = $value;
                }
            }
        }

        return ['status' => $status, 'body' => (string) $body, 'location' => $location, 'headers' => $collected];
    }
}
