<?php

declare(strict_types=1);

/**
 * @author  Foma Tuturov <fomiash@yandex.ru>
 */

// All requests are directed to this file.
// Все запросы направляются в этот файл.

define('HLEB_START', microtime(true));
define('HLEB_PUBLIC_DIR', realpath(__DIR__));
define('HLEB_GLOBAL_DIR', realpath(__DIR__ . '/../'));

// Собственные пути приложения (не зависят от констант фреймворка).
define('APP_PUBLIC_DIR', realpath(__DIR__));
define('APP_ROOT', realpath(__DIR__ . '/../'));

// Настройки окружения из .env (если файл есть).
require_once APP_ROOT . '/app/Bootstrap/Env.php';
\App\Bootstrap\Env::load(APP_ROOT . '/.env');

// Классы плагинов нужны уже при разборе их маршрутов (до boot плагинов).
require_once APP_ROOT . '/app/Services/Plugins/PluginAutoloader.php';
\App\Services\Plugins\PluginAutoloader::register(APP_ROOT);

// Пока нет отметки об установке — ведём на мастер установки.
if (PHP_SAPI !== 'cli' && !is_file(APP_ROOT . '/storage/installed.lock')) {
    header('Location: /install.php', true, 302);
    exit;
}

// Политика безопасности: HTTP-заголовки.
// Устанавливается здесь (в точке входа), чтобы покрывать в т.ч. страницы
// ошибок и не зависеть от режима сессий (standard/async) фреймворка.
if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    // CSP: в production — строгий (script-src 'self'); в debug режиме разрешаем
    // inline-скрипты, т.к. debug-панель фреймворка их подключает.
    // Политика строится в едином месте — App\Services\Security\Csp.
    require_once APP_ROOT . '/app/Services/Security/Csp.php';
    require_once APP_ROOT . '/app/Services/Security/SessionPolicy.php';
    $debugOn = \App\Bootstrap\Env::debug();
    header('Content-Security-Policy: ' . \App\Services\Security\Csp::policy($debugOn));

    $isSecure = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);
    if ($isSecure) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    // Cookie сессии: HttpOnly, SameSite=Lax, Secure на HTTPS и строгий режим —
    // чужой идентификатор сессии из cookie не принимается.
    \App\Services\Security\SessionPolicy::apply($isSecure);
}

// Общие заголовки (дополняются поверх политики выше).
// X-Powered-By: не подменяем значение, а убираем заголовок.
header_remove('X-Powered-By');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
// ... //

// Initialization.
// Инициализация.
require __DIR__ . '/../vendor/phphleb/framework/bootstrap.php';
