<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// Стабильный ключ подписи: токены не должны зависеть от окружения машины.
putenv('APP_KEY=test-signing-key-0123456789abcdef0123456789abcdef');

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
