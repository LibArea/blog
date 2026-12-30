<?php

declare(strict_types=1);

/**
 * Установка из консоли (без браузера):
 *
 *   php bin/install.php \
 *       --host=localhost --port=3306 --name=myblog --user=root --pass= \
 *       --email=admin@example.com --username=admin --password=Secret123 \
 *       --site-name="Мой блог" --site-description="Заметки и статьи"
 *
 * Без аргументов задаёт вопросы интерактивно.
 */

require __DIR__ . '/../app/Services/Installer.php';

$installer = new \App\Services\Installer(dirname(__DIR__));

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Этот скрипт запускается только из консоли.\n");
}

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/u', $arg, $m)) {
        $options[$m[1]] = $m[2] ?? '';
    }
}

function ask(string $key, string $question, array $options, bool $secret = false): string
{
    if (array_key_exists($key, $options)) {
        return (string) $options[$key];
    }

    echo $question . ': ';
    if ($secret && DIRECTORY_SEPARATOR === '/') {
        shell_exec('stty -echo');
        $value = trim((string) fgets(STDIN));
        shell_exec('stty echo');
        echo PHP_EOL;

        return $value;
    }

    return trim((string) fgets(STDIN));
}

echo "=== Установка блога ===\n\n";

if ($installer->isInstalled()) {
    fwrite(STDERR, "Установка уже выполнена (storage/installed.lock). Удалите файл, чтобы начать заново.\n");
    exit(1);
}

$failed = [];
foreach ($installer->requirements() as $check) {
    if (!$check['ok']) {
        $failed[] = $check['label'] . ' (' . $check['hint'] . ')';
    }
}
if ($failed !== []) {
    fwrite(STDERR, "Не выполнены требования:\n  - " . implode("\n  - ", $failed) . "\n");
    exit(1);
}
echo "Требования: ок\n";

$host = ask('host', 'Хост БД', $options) ?: 'localhost';
$port = (int) (ask('port', 'Порт', $options) ?: 3306);
$name = ask('name', 'Имя базы', $options) ?: 'myblog';
$user = ask('user', 'Пользователь БД', $options) ?: 'root';
$pass = ask('pass', 'Пароль БД', $options, true);

$test = $installer->testDatabase($host, $port, $name, $user, $pass);
if (!$test['ok']) {
    fwrite(STDERR, 'Ошибка: ' . ($test['error'] ?? 'не удалось подключиться') . "\n");
    exit(1);
}
echo "База: ок\n";

$installer->writeConfig($host, $port, $name, $user, $pass);

$migration = $installer->migrate();
if (!$migration['ok']) {
    fwrite(STDERR, "Миграции не применились:\n" . $migration['output'] . "\n");
    exit(1);
}
echo "Миграции: ок\n";

$email = ask('email', 'Email администратора', $options);
$username = ask('username', 'Имя администратора', $options) ?: 'admin';
$password = ask('password', 'Пароль администратора', $options, true);
$siteName = ask('site-name', 'Название сайта', $options) ?: 'Мой блог';
$siteDescription = ask('site-description', 'Описание сайта', $options);

$admin = $installer->createAdmin($email, $username, $password, $siteName, $siteDescription);
if (!$admin['ok']) {
    fwrite(STDERR, 'Ошибка: ' . ($admin['error'] ?? 'не удалось создать администратора') . "\n");
    exit(1);
}

if (!$installer->lock($siteName)) {
    fwrite(STDERR, "Ошибка: не удалось записать storage/installed.lock — проверьте права на папку storage и повторите установку.\n");
    exit(1);
}

echo "\nГотово. Админка: /admin, вход: " . $email . "\n";
echo "После установки удалите или закройте доступ к bin/install.php на рабочем сервере.\n";
