<?php

declare(strict_types=1);

/**
 * Веб-мастер установки. Открывается как /install.php и не зависит от фреймворка,
 * чтобы работать до того, как настроена база данных.
 */

require_once __DIR__ . '/../app/Services/Installer.php';
require_once __DIR__ . '/../app/Services/Security/SessionPolicy.php';

$installer = new \App\Services\Installer(dirname(__DIR__));

\App\Services\Security\SessionPolicy::apply(
    \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER)
);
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
$installToken = $installed ? '' : $installer->installToken();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$installed) {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Сессия устарела, обновите страницу.';
        $step = 'requirements';
    } elseif (!$installer->verifyInstallToken((string) ($_POST['install_token'] ?? ''))) {
        $errors[] = 'Секрет мастера устарел — откройте страницу установки заново.';
        $step = 'requirements';
    } elseif ($step === 'database_open') {
        // Кнопка «Продолжить» на шаге проверок только открывает форму БД,
        // не запуская проверку подключения с пустыми полями.
        $step = 'database';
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
        } elseif (!$installer->lock(trim((string) ($_POST['site_name'] ?? '')))) {
            $errors[] = 'Не удалось записать storage/installed.lock — проверьте права на папку storage.';
            $step = 'admin';
        } else {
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
    <link rel="stylesheet" href="assets/css/vendor/bootstrap/bootstrap.min.css">
    <style>
        /* Мастер установки: только то, чего нет в Bootstrap. */
        body { background: #f1f5f9; color: #0f172a; }
        .install-wrap { max-width: 680px; }
        .install-steps { display: flex; flex-wrap: wrap; gap: .25rem .75rem;
                         font-size: .8125rem; color: #64748b; }
        .install-steps span + span::before { content: "·"; margin-right: .75rem; color: #94a3b8; }
        @media (max-width: 575.98px) { .install-steps span + span::before { display: none; } }
    </style>
</head>
<body>
<div class="container py-4 py-md-5 install-wrap">
    <h1 class="h3 mb-2">Установка блога</h1>
    <p class="text-secondary mb-4">Три шага: проверка окружения, подключение к базе, учётная запись администратора.</p>

    <div class="install-steps mb-3">
        <span>1. Окружение</span>
        <span>2. База данных</span>
        <span>3. Администратор</span>
    </div>

    <?php foreach ($errors as $error): ?>
        <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
    <?php endforeach; ?>
    <?php if ($notice !== '' && !$errors): ?>
        <div class="alert alert-success" role="alert"><?= e($notice) ?></div>
    <?php endif; ?>

    <div class="card shadow-sm">
        <div class="card-body p-4">
            <?php if ($step === 'installed'): ?>
                <p class="mb-2"><strong>Блог уже установлен.</strong> Файл <code>storage/installed.lock</code> на месте.</p>
                <p class="text-secondary small mb-0">Чтобы запустить установку заново, удалите этот файл и очистите базу данных.</p>
            <?php elseif ($step === 'done'): ?>
                <p class="mb-3"><strong>Готово.</strong> Администратор создан, установка зафиксирована.</p>
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <a class="btn btn-primary" href="/admin">Перейти в админку</a>
                    <a class="btn btn-outline-secondary" href="/">Открыть сайт</a>
                </div>
                <p class="text-secondary small mb-0">Не забудьте удалить или закрыть файл <code>public/install.php</code> на рабочем сервере.</p>
            <?php elseif ($step === 'database'): ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="install_token" value="<?= e($installToken) ?>">
                    <input type="hidden" name="step" value="database">
                    <div class="row g-3">
                        <div class="col-12 col-md-8">
                            <label for="host" class="form-label">Хост</label>
                            <input class="form-control" id="host" name="host" value="<?= e($dbValues['host']) ?>" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="port" class="form-label">Порт</label>
                            <input class="form-control" id="port" name="port" type="number" value="<?= e($dbValues['port']) ?>" required>
                        </div>
                        <div class="col-12">
                            <label for="name" class="form-label">Имя базы данных</label>
                            <input class="form-control" id="name" name="name" value="<?= e($dbValues['name']) ?>" required>
                            <div class="form-text">Латиница, цифры, подчёркивание и дефис. База будет создана, если её нет.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="user" class="form-label">Пользователь</label>
                            <input class="form-control" id="user" name="user" value="<?= e($dbValues['user']) ?>" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="pass" class="form-label">Пароль</label>
                            <input class="form-control" id="pass" name="pass" type="password" value="">
                        </div>
                    </div>
                    <button class="btn btn-primary mt-4" type="submit">Проверить и применить миграции</button>
                </form>
            <?php elseif ($step === 'admin'): ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="install_token" value="<?= e($installToken) ?>">
                    <input type="hidden" name="step" value="admin">
                    <div class="row g-3">
                        <div class="col-12 col-md-6">
                            <label for="site_name" class="form-label">Название сайта</label>
                            <input class="form-control" id="site_name" name="site_name" value="<?= e($adminValues['site_name']) ?>" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="site_description" class="form-label">Описание</label>
                            <input class="form-control" id="site_description" name="site_description" value="<?= e($adminValues['site_description']) ?>">
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="username" class="form-label">Имя администратора</label>
                            <input class="form-control" id="username" name="username" value="<?= e($adminValues['username']) ?>" required>
                        </div>
                        <div class="col-12 col-md-6">
                            <label for="email" class="form-label">Email</label>
                            <input class="form-control" id="email" name="email" type="email" value="<?= e($adminValues['email']) ?>" required>
                        </div>
                        <div class="col-12">
                            <label for="password" class="form-label">Пароль</label>
                            <input class="form-control" id="password" name="password" type="password" required>
                            <div class="form-text">Не короче 8 символов, буквы и хотя бы одна цифра.</div>
                        </div>
                    </div>
                    <button class="btn btn-primary mt-4" type="submit">Завершить установку</button>
                </form>
            <?php else: ?>
                <ul class="list-group list-group-flush mb-3">
                    <?php foreach ($installer->requirements() as $check): ?>
                        <li class="list-group-item px-0">
                            <div class="d-flex justify-content-between align-items-center gap-2">
                                <span><?= e($check['label']) ?></span>
                                <span class="fw-semibold text-nowrap <?= $check['ok'] ? 'text-success' : 'text-danger' ?>">
                                    <?= $check['ok'] ? 'ок' : 'нет' ?>
                                </span>
                            </div>
                            <?php if ($check['hint'] !== ''): ?>
                                <div class="small text-body-secondary text-break mt-1"><?= e($check['hint']) ?></div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php if ($installer->requirementsPassed()): ?>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="install_token" value="<?= e($installToken) ?>">
                        <input type="hidden" name="step" value="database_open">
                        <button class="btn btn-primary" type="submit">Продолжить</button>
                    </form>
                <?php else: ?>
                    <p class="text-danger fw-semibold mb-0">Исправьте пункты с «нет» и обновите страницу.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>