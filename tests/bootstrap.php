<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/SettingsFactory.php';

// Юнит-тестам не нужен полный контейнер HLEB, но сервисы строят URL по именам
// маршрутов. Резолвер ниже читает те же routes/map.php, что и приложение.
$routeMap = [];
$routePrefix = '';
foreach (file(dirname(__DIR__) . '/routes/map.php') ?: [] as $line) {
    if (preg_match("/->prefix\('([^']+)'\)/", $line, $match) === 1) {
        $routePrefix = rtrim($match[1], '/');
    }
    if (trim($line) === 'Route::endGroup();') {
        $routePrefix = '';
    }
    if (preg_match("/Route::(get|post)\('([^']+)'/", $line, $match) === 1
        && preg_match("/->name\('([^']+)'\)/", $line, $nameMatch) === 1
    ) {
        $path = $routePrefix . $match[2];
        if ($path === '') {
            $path = '/';
        }
        $routeMap[strtolower($match[1])][$nameMatch[1]] = $path;
    }
}
$GLOBALS['routeMap'] = $routeMap;

if (!function_exists('route')) {
    /**
     * @param array<string, scalar> $params
     */
    function route(string $name, array $params = [], string $method = 'get'): string
    {
        $map = $GLOBALS['routeMap'][strtolower($method)] ?? [];
        if (!isset($map[$name])
            && preg_match('/^([a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*)\.(.+)$/', $name, $localeMatch) === 1
            && isset($map[$localeMatch[2]])
        ) {
            $basePath = $map[$localeMatch[2]];
            $map[$name] = $basePath === '/' ? '/' . $localeMatch[1] : '/' . $localeMatch[1] . $basePath;
        }
        if (!isset($map[$name])) {
            throw new \InvalidArgumentException("Unknown route name: {$name}");
        }

        $path = preg_replace_callback(
            '/\{([^}?]+)\?\}/',
            static fn (array $m): string => array_key_exists($m[1], $params) ? (string) $params[$m[1]] : '',
            $map[$name]
        );
        $path = (string) preg_replace_callback(
            '/\{([^}?]+)\}/',
            static function (array $m) use ($params, $name): string {
                if (!array_key_exists($m[1], $params)) {
                    throw new \InvalidArgumentException("Missing route parameter {$m[1]} for {$name}");
                }

                return (string) $params[$m[1]];
            },
            (string) $path
        );
        $path = (string) preg_replace('#/+#', '/', $path);

        return $path === '' ? '/' : $path;
    }

    /**
     * @param array<string, scalar> $params
     */
    function route_absolute(string $name, array $params = [], string $method = 'get'): string
    {
        return \App\Services\Http\Url::absoluteFromApp(route($name, $params, $method));
    }
}

require_once dirname(__DIR__) . '/app/helpers.php';

// Стабильный ключ подписи: токены не должны зависеть от окружения машины.
putenv('APP_KEY=test-signing-key-0123456789abcdef0123456789abcdef');

// Тестовые логи пишем во временный каталог, а не в storage/logs проекта.
$testLogDir = sys_get_temp_dir() . '/myblog-hleb2-tests/logs';
@mkdir($testLogDir, 0775, true);
putenv('APP_LOG_DIR=' . $testLogDir);

// Локаль без обращения к базе и заголовкам браузера.
$_COOKIE['lang'] = 'ru';
$_SERVER['HTTP_HOST'] = 'myblog-hleb2.local';

// Минимальная копия хелпера фреймворка: DataType::asString() вызывает его
// при чтении POST-полей, а полная инициализация HLEB в юнит-тестах не нужна.
if (!function_exists('hl_clear_tags')) {
    function hl_clear_tags(mixed $value): mixed
    {
        if (empty($value)) {
            return $value;
        }
        if (is_string($value)) {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    unset($value[$key]);
                    $value[hl_clear_tags($key)] = hl_clear_tags($item);
                } else {
                    $value[$key] = hl_clear_tags($item);
                }
            }
        }

        return $value;
    }
}
