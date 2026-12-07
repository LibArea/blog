<?php

declare(strict_types=1);

/**
 * Веб-мастер установки. Открывается как /install.php и не зависит от фреймворка,
 * чтобы работать до того, как настроена база данных.
 */

require __DIR__ . '/../app/Services/Installer.php';

$installer = new Installer(dirname(__DIR__));

ini_set('session.cookie_httponly', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_samesite', 'Lax');
session_start();

if (!isset($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['install_csrf'];

$step = (string) ($_POST['step'] ?? 'requirements');
$errors = [];
$notice = '';
$dbValues = [
    'host' => (string) ($_POST['host'] ?? 'localhost'),
    'port' => (string) ($_POST['port'] ?? '3306'),
    'name' => (string) ($_POST['name'] ?? 'myblog'),
    'user' => (string) ($_POST['user'] ?? 'root'),
];
$adminValues = [
    'email' => (string) ($_POST['email'] ?? ''),
    'username' => (string) ($_POST['username'] ?? ''),
    'site_name' => (string) ($_POST['site_name'] ?? 'Мой блог'),
    'site_description' => (string) ($_POST['site_description'] ?? ''),
];

$installed = $installer->isInstalled();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$installed) {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Сессия устарела, обновите страницу.';
        $step = 'requirements';
    } elseif ($step === 'database') {
        $port = (int) ($_POST['port'] ?? 3306);
        $result = $installer->testDatabase(
            (string) ($_POST['host'] ?? ''),
            $port,
            (string) ($_POST['name'] ?? ''),
            (string) ($_POST['user'] ?? ''),
            (string) ($_POST['pass'] ?? '')
        );

        if (!$result['ok']) {
            $errors[] = (string) ($result['error'] ?? 'Не удалось подключиться.');
            $step = 'database';
        } else {
            try {
                $installer->writeConfig(
                    (string) ($_POST['host'] ?? ''),
                    $port,
                    (string) ($_POST['name'] ?? ''),
                    (string) ($_POST['user'] ?? ''),
                    (string) ($_POST['pass'] ?? '')
                );
                // Миграции идут внутри PHP: на дешёвом хостинге 30 секунд
                // по умолчанию может не хватить.
                @set_time_limit(300);
                $migration = $installer->migrate();
                if (!$migration['ok']) {
                    $errors[] = 'Миграции не применились: ' . $migration['output'];
                    $step = 'database';
                } else {
                    $step = 'admin';
                    $notice = 'База настроена, таблицы созданы.';
                }
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                $step = 'database';
            }
        }
    } elseif ($step === 'admin') {
        $result = $installer->createAdmin(
            (string) ($_POST['email'] ?? ''),
            (string) ($_POST['username'] ?? ''),
            (string) ($_POST['password'] ?? ''),
            trim((string) ($_POST['site_name'] ?? '')),
            trim((string) ($_POST['site_description'] ?? ''))
        );

        if (!$result['ok']) {
            $errors[] = (string) ($result['error'] ?? 'Не удалось создать администратора.');
            $step = 'admin';
        } else {
            $installer->lock(trim((string) ($_POST['site_name'] ?? '')));
            $step = 'done';
        }
    }
}

if ($installed && $step !== 'done') {
    $step = 'installed';
}

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Установка блога</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
               background: #f1f5f9; color: #0f172a; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 40px 16px; }
        h1 { font-size: 24px; margin: 0 0 8px; }
        p.lead { margin: 0 0 24px; color: #475569; }
        .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 24px; }
        .step { display: flex; gap: 8px; margin-bottom: 20px; font-size: 13px; color: #64748b; }
        .step b { color: #4f46e5; }
        label { display: block; font-size: 14px; font-weight: 600; margin: 14px 0 6px; }
        input[type=text], input[type=email], input[type=password], input[type=number] {
            width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 15px;
        }
        input:focus { outline: 2px solid #c7d2fe; border-color: #6366f1; }
        button { margin-top: 20px; padding: 11px 18px; border: 0; border-radius: 8px; background: #4f46e5;
                 color: #fff; font-size: 15px; font-weight: 600; cursor: pointer; }
        button:hover { background: #4338ca; }
        .muted { color: #64748b; font-size: 13px; }
        .alert { border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 14px; }
        .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .alert-ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
        ul.checks { list-style: none; padding: 0; margin: 0 0 8px; }
        ul.checks li { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 14px; }
        ul.checks li:last-child { border-bottom: 0; }
        .ok { color: #15803d; font-weight: 600; }
        .bad { color: #b91c1c; font-weight: 600; }
        code { background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-size: 13px; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>Установка блога</h1>
    <p class="lead">Три шага: проверка окружения, подключение к базе, учётная запись администратора.</p>

    <div class="step">
        <span>1. Окружение</span> · <span>2. База данных</span> · <span>3. Администратор</span>
    </div>

    <?php foreach ($errors as $error): ?>
        <div class="alert alert-error"><?= e($error) ?></div>
    <?php endforeach; ?>
    <?php if ($notice !== '' && !$errors): ?>
        <div class="alert alert-ok"><?= e($notice) ?></div>
    <?php endif; ?>

    <div class="card">
        <?php if ($step === 'installed'): ?>
            <p><b>Блог уже установлен.</b> Файл <code>storage/installed.lock</code> на месте.</p>
            <p class="muted">Чтобы запустить установку заново, удалите этот файл и очистите базу данных.</p>
        <?php elseif ($step === 'done'): ?>
            <p><b>Готово.</b> Администратор создан, установка зафиксирована.</p>
            <p><a href="/admin">Перейти в админку</a> · <a href="/">Открыть сайт</a></p>
            <p class="muted">Не забудьте удалить или закрыть файл <code>public/install.php</code> на рабочем сервере.</p>
        <?php elseif ($step === 'database' || $step === 'admin'): ?>
            <?php if ($step === 'database'): ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="step" value="database">
                    <label for="host">Хост</label>
                    <input id="host" name="host" value="<?= e($dbValues['host']) ?>" required>
                    <label for="port">Порт</label>
                    <input id="port" name="port" type="number" value="<?= e($dbValues['port']) ?>" required>
                    <label for="name">Имя базы данных</label>
                    <input id="name" name="name" value="<?= e($dbValues['name']) ?>" required>
                    <p class="muted">База будет создана, если её нет.</p>
                    <label for="user">Пользователь</label>
                    <input id="user" name="user" value="<?= e($dbValues['user']) ?>" required>
                    <label for="pass">Пароль</label>
                    <input id="pass" name="pass" type="password" value="">
                    <button type="submit">Проверить и применить миграции</button>
                </form>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="step" value="admin">
                    <label for="site_name">Название сайта</label>
                    <input id="site_name" name="site_name" value="<?= e($adminValues['site_name']) ?>" required>
                    <label for="site_description">Описание</label>
                    <input id="site_description" name="site_description" value="<?= e($adminValues['site_description']) ?>">
                    <label for="username">Имя администратора</label>
                    <input id="username" name="username" value="<?= e($adminValues['username']) ?>" required>
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="<?= e($adminValues['email']) ?>" required>
                    <label for="password">Пароль</label>
                    <input id="password" name="password" type="password" required>
                    <p class="muted">Не короче 8 символов, буквы и хотя бы одна цифра.</p>
                    <button type="submit">Завершить установку</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <ul class="checks">
                <?php foreach ($installer->requirements() as $check): ?>
                    <li>
                        <span><?= e($check['label']) ?></span>
                        <span class="<?= $check['ok'] ? 'ok' : 'bad' ?>">
                            <?= $check['ok'] ? 'ок' : 'нет' ?><?= $check['hint'] !== '' ? ' · ' . e($check['hint']) : '' ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if ($installer->requirementsPassed()): ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="step" value="database">
                    <button type="submit">Продолжить</button>
                </form>
            <?php else: ?>
                <p class="bad">Исправьте пункты с «нет» и обновите страницу.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
