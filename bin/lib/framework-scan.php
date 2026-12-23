<?php

declare(strict_types=1);

/**
 * Поиск зависимостей от фреймворка Hleb в одном PHP-файле.
 *
 * Общий сканер для check-framework-in-services.php и report-framework-surface.php.
 * Смотрит только код (комментарии и строковые литералы пропускаются) и находит:
 *   - namespace `Hleb\*`     — классы фреймворка;
 *   - namespace `Phphleb\*`  — пакет миграций фреймворка;
 *   - константы `HLEB_*`     — например HLEB_PUBLIC_DIR;
 *   - глобальный фасад `Route::` — маршруты Hleb (routes/map.php, routes/plugins.php).
 *
 * @return list<array{kind:string, line:int, text:string}>
 */
function frameworkScanFile(string $path): array
{
    $content = file_get_contents($path);
    if ($content === false) {
        return [];
    }

    $tokens = token_get_all($content);
    $found = [];

    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            continue;
        }

        [$id, $text, $line] = $token;

        if (in_array($id, [
            T_COMMENT,
            T_DOC_COMMENT,
            T_CONSTANT_ENCAPSED_STRING,
            T_ENCAPSED_AND_WHITESPACE,
            T_INLINE_HTML,
        ], true)) {
            continue;
        }

        // Глобальный фасад маршрутизатора Hleb: Route::get(...), \Route::... и т. п.
        if (($id === T_STRING && $text === 'Route')
            || ($id === T_NAME_FULLY_QUALIFIED && $text === '\\Route')
        ) {
            $next = $tokens[$index + 1] ?? null;
            $prev = $tokens[$index - 1] ?? null;
            $prevIsMember = is_array($prev)
                && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NS_SEPARATOR], true);

            if (is_array($next) && $next[0] === T_DOUBLE_COLON && !$prevIsMember) {
                $found[] = ['kind' => 'Route::', 'line' => $line, 'text' => 'Route::'];
            }
            continue;
        }

        if ($id !== T_STRING
            && $id !== T_NAME_QUALIFIED
            && $id !== T_NAME_FULLY_QUALIFIED
            && $id !== T_NAME_RELATIVE
        ) {
            continue;
        }

        if (str_contains($text, 'Phphleb\\')) {
            $kind = 'Phphleb\\';
        } elseif (str_contains($text, 'Hleb\\')) {
            $kind = 'Hleb\\';
        } elseif (preg_match('/^HLEB_[A-Z0-9_]+$/', $text) === 1) {
            $kind = 'HLEB_*';
        } else {
            continue;
        }

        $found[] = ['kind' => $kind, 'line' => $line, 'text' => $text];
    }

    return $found;
}

/**
 * Относительный путь для показа в отчёте (с прямыми слэшами).
 */
function frameworkRelativePath(string $path, string $root): string
{
    $normalized = str_replace('\\', '/', $path);
    $base = rtrim(str_replace('\\', '/', $root), '/') . '/';

    return str_starts_with($normalized, $base) ? substr($normalized, strlen($base)) : $normalized;
}

/**
 * PHP-файлы каталога (рекурсивно) или явно указанного файла.
 *
 * Явно переданный файл берётся как есть — например `console` без расширения.
 *
 * @param array<int, string> $paths путь к каталогу или файлу
 * @return list<string>
 */
function frameworkScanPaths(array $paths): array
{
    $result = [];

    foreach ($paths as $path) {
        if (is_file($path)) {
            $result[] = $path;
            continue;
        }

        if (!is_dir($path)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $result[] = $file->getPathname();
            }
        }
    }

    sort($result);

    return $result;
}
