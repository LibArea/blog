<?php
/**
 * @author  Foma Tuturov <fomiash@yandex.ru>
 */

// All requests are directed to this file.
// Все запросы направляются в этот файл.

define('HLEB_START', microtime(true));
define('HLEB_PUBLIC_DIR', realpath(__DIR__));
define('HLEB_GLOBAL_DIR', realpath(__DIR__ . '/../'));

// Настройки окружения из .env (если файл есть).
require_once HLEB_GLOBAL_DIR . '/app/Bootstrap/Env.php';
\App\Bootstrap\Env::load(HLEB_GLOBAL_DIR . '/.env');

// Пока нет отметки об установке — ведём на мастер установки.
if (PHP_SAPI !== 'cli' && !is_file(HLEB_GLOBAL_DIR . '/storage/installed.lock')) {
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
    $debugOn = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
    $cspScriptSrc = $debugOn ? "'self' 'unsafe-inline'" : "'self'";
    header(
        "Content-Security-Policy: "
        . "default-src 'self'; "
        . "img-src 'self' data: https:; "
        . "style-src 'self' 'unsafe-inline'; "
        . "script-src $cspScriptSrc; "
        . "base-uri 'self'; form-action 'self'; frame-ancestors 'none'"
    );

    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    if ($isSecure) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }

    // Строгая cookie сессии: HttpOnly + SameSite=Lax (Secure — в production по HTTPS).
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_samesite', 'Lax');
}

// Общие заголовки (дополняются поверх политики выше).
header('X-Powered-By: -');
// ... //

// Initialization.
// Инициализация.
require __DIR__ . '/../vendor/phphleb/framework/bootstrap.php';
