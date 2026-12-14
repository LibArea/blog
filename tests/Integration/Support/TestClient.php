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
     * @return array{status: int, body: string, location: string}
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
        // Встроенный сервер PHP однонитевой и стартует не сразу: при высокой
        // нагрузке теста первый запрос может не уложиться в таймаут (HTTP 0).
        // Пара повторов убирает случайные обрывы CI.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $page = $this->get('/login')['body'];
            $token = $this->csrf($page);

            $result = $this->request('/login', [
                'csrf' => $token,
                'email' => $this->app->email,
                'password' => $this->app->password,
            ], false);

            if ($result['status'] === 302) {
                return;
            }

            if ($attempt < 2) {
                usleep(300000);
            }
        }

        throw new RuntimeException('Вход не удался: HTTP ' . $result['status']);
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
     * @return array{status: int, body: string, location: string}
     */
    private function single(string $url, ?array $data): array
    {
        $headers = [
            'Accept: text/html,application/json',
            'Connection: close',
        ];

        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }

        $options = [
            'http' => [
                'method' => $data === null ? 'GET' : 'POST',
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 15,
            ],
        ];

        if ($data !== null) {
            $options['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
            $options['http']['content'] = http_build_query($data);
        }

        $body = @file_get_contents($url, false, stream_context_create($options));
        $responseHeaders = $http_response_header ?? [];

        $status = 0;
        $location = '';
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches)) {
                $status = (int) $matches[1];
                continue;
            }

            if (stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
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

        return ['status' => $status, 'body' => (string) $body, 'location' => $location];
    }
}
