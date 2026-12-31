<?php

declare(strict_types=1);

/**
 * Проверка: в сервисах, моделях и плагинах не должно появляться новых
 * обращений к сервис-локаторам ContainerFactory::getSingleton() и
 * SettingsLocator::get().
 *
 * Политика legacy-фасадов до 1.0: существующие фасады и локаторы сохраняются
 * только для уже написанных вызовов; новые вызовы запрещены. Для нового кода —
 * конструкторная инъекция или штатный контейнер ($this->container->...).
 * Baseline ниже фиксирует текущий технический долг и не должен пополняться;
 * он снимается по мере перевода на DI. Новые вызовы в других файлах запрещены.
 *
 *   php bin/check-static-services.php            # показ проблем
 *   php bin/check-static-services.php --check    # CI: ненулевой код при проблемах
 */

$root = dirname(__DIR__);
$scanDirs = [$root . '/app/Services', $root . '/app/Models', $root . '/plugins'];

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$ci = in_array('--check', $argv, true);

foreach ($scanDirs as $dir) {
    if (!is_dir($dir)) {
        fwrite(STDERR, "Каталог не найден: $dir\n");
        exit(1);
    }
}

// Baseline legacy-фасадов до 1.0: только существующий технический долг.
// Новые файлы сюда добавлять нельзя; новые вызовы запрещены.
$baseline = [
    // ContainerFactory::getSingleton()
    'app/Services/Content/EntryTypes.php',
    'app/Services/Security/ResponseHeaders.php',
    'app/Services/Auth/AuthService.php',
    'app/Services/Plugins/PluginSettings.php',
    'app/Services/Content/PluginTypes.php',
    'app/Services/OAuth/OAuthRegistry.php',
    'app/Services/Backup/BackupService.php',
    'app/Services/I18n/TranslatorService.php',
    'plugins/newsletter/NewsletterMailer.php',
    'plugins/series/SeriesService.php',
    // SettingsLocator::get()
    'app/Services/Http/AuthorUrl.php',
    'app/Services/I18n/ContentI18n.php',
    'app/Services/I18n/LocaleResolver.php',
    'app/Services/Payments/DonationSettings.php',
    'app/Services/Profile/DonationUrl.php',
    'app/Services/Profile/ProfileFields.php',
    'app/Services/Reactions/ReactionSettings.php',
    'app/Services/Security/Gate.php',
    'app/Services/Security/RoleRegistry.php',
    'app/Services/Seo/IndexNow.php',
    'app/Services/Seo/StructuredData.php',
    'app/Services/Seo/YandexWebmaster.php',
    'app/Services/Settings/BlogMode.php',
    'app/Models/Settings.php',
];

$patterns = [
    'ContainerFactory::getSingleton(',
    'SettingsLocator::get(',
];

$violations = [];

foreach ($scanDirs as $dir) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
        if (in_array($relative, $baseline, true)) {
            continue;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            continue;
        }
        foreach ($patterns as $needle) {
            $pos = 0;
            while (($pos = strpos($content, $needle, $pos)) !== false) {
                $line = substr_count(substr($content, 0, $pos), "\n") + 1;
                $violations[] = sprintf(
                    '%s:%d: %s',
                    $relative,
                    $line,
                    trim(explode("\n", substr($content, $pos))[0])
                );
                $pos += strlen($needle);
            }
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "Новые обращения к сервис-локаторам (используйте DI через конструктор или контейнер):\n");
    foreach ($violations as $v) {
        fwrite(STDERR, "  $v\n");
    }
    exit($ci ? 1 : 0);
}

fwrite(STDOUT, "OK: новых обращений к ContainerFactory::getSingleton и SettingsLocator::get нет\n");
exit(0);
