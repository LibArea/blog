<?php

declare(strict_types=1);

/**
 * Поиск ключей переводов без перевода.
 *
 * Находит ключи, которые используются в коде (Twig-шаблоны и PHP), но
 * отсутствуют в словарях app/Lang/{locale}/*.php (или одиночном
 * app/Lang/{locale}.php), и расхождения ключей между локалями.
 *
 * Тест tests/LangParityTest.php следит за равенством наборов ru/en, но
 * ловит проблему ПОСЛЕ того, как забытый ключ уже попал в интерфейс
 * (и не знает о ключах, которых нет ни в один словарь). Этот скрипт
 * проверяет обе вещи заранее, прямо из консоли:
 *
 *   php bin/lang-scan.php
 *
 * Режим CI с ненулевым кодом при найденных проблемах:
 *
 *   php bin/lang-scan.php --check
 *
 * Ключи, передаваемые в t()/n() через переменную (а не строковый литерал),
 * или собираемые конкатенацией ('status.check_' . $key) статически не
 * извлекаются — считаются динамикой и пропускаются.
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из консоли.\n");
}

$check = false;
$verbose = false;
$asJson = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--check') {
        $check = true;
    } elseif ($arg === '--verbose') {
        $verbose = true;
    } elseif ($arg === '--json') {
        $asJson = true;
    }
}

/**
 * Собрать ключи, упомянутые в коде: Twig и PHP.
 *
 * @return array<string, list<string>>  ключ => список файлов
 */
function collectUsedKeys(string $root): array
{
    $used = [];
    $prefixes = [];

    foreach (allFiles($root . '/themes') as $file) {
        if (substr($file, -5) !== '.twig') {
            continue;
        }
        $contents = (string) file_get_contents($file);
        foreach (extractTwigKeys($contents) as $key) {
            $used[$key][] = shortPath($root, $file);
        }
        foreach (extractConcatPrefixesTwig($contents) as $prefix) {
            $prefixes[$prefix][] = shortPath($root, $file);
        }
    }

    foreach (allFiles($root . '/app') as $file) {
        if (substr($file, -4) !== '.php' || str_contains(str_replace('\\', '/', $file), '/Lang/')) {
            continue;
        }
        $contents = (string) file_get_contents($file);
        foreach (extractPhpKeys($contents) as $key) {
            $used[$key][] = shortPath($root, $file);
        }
        foreach (extractConcatPrefixesPhp($contents) as $prefix) {
            $prefixes[$prefix][] = shortPath($root, $file);
        }
    }

    foreach (allFiles($root . '/plugins') as $file) {
        $normalized = str_replace('\\', '/', $file);
        if (str_contains($normalized, '/lang/') || !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['php', 'twig', 'json'], true)) {
            continue;
        }
        $contents = (string) file_get_contents($file);
        foreach (extractPluginKeys($contents) as $key) {
            $used[$key][] = shortPath($root, $file);
        }
        if (substr($file, -5) === '.twig') {
            foreach (extractTwigKeys($contents) as $key) {
                $used[$key][] = shortPath($root, $file);
            }
            foreach (extractConcatPrefixesTwig($contents) as $prefix) {
                $prefixes[$prefix][] = shortPath($root, $file);
            }
        }
    }

    ksort($used);
    ksort($prefixes);

    return ['keys' => $used, 'prefixes' => $prefixes];
}

/** Все файлы в каталоге рекурсивно. */
function allFiles(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

/**
 * Ключи из Twig: __('a.b'), __("a.b", {...}), t('a.b'), n('a.b', n).
 *
 * Функции do_action/apply_filters/theme_asset/asset — не переводы, их аргументы
 * вырезаются до поиска. \b перед функцией не даёт матчить окончания слов
 * (captcha_widget('comment')), а негативный просмотр после кавычки отсекает
 * конкатенацию __('role.' ~ role).
 *
 * @return list<string>
 */
function extractTwigKeys(string $contents): array
{
    $keys = [];
    // \b перед функцией, чтобы не матчить окончания слов (captcha_widget('comment')).
    // Пути вроде asset('js/x.js') не проходят [a-z][a-zA-Z0-9_.]* из-за слэша,
    // поэтому отдельный вырез asset()/do_action() не нужен и только ломался на
    // вложенных скобках.
    $pattern = '/\b(?:__|t|n)\s*\(\s*[\'"]([a-z][a-zA-Z0-9_.]*)[\'"]/i';
    if (preg_match_all($pattern, $contents, $m)) {
        $keys = $m[1];
    }

    return array_values(array_unique($keys));
}

/**
 * Ключи из PHP: t('a.b'), ->t('a.b'), TranslatorService::instance()->t('a.b'),
 * ($this->t)('a.b').
 *
 * Ключ-префикс конкатенации t('status.check_' . $key) распознаётся позже,
 * в обработке результата (префиксы конкатенации), поэтому здесь регекс
 * собирает все строковые литералы после вызова перевода.
 *
 * @return list<string>
 */
function extractPhpKeys(string $contents): array
{
    $keys = [];

    // Обычные вызовы: ->t('..'), t('..'), TranslatorService::instance()->t('..').
    $pattern = '/(?:\b\-\>t|\bt|TranslatorService::instance\(\)->t)\s*\(\s*'
        . '[\'"]([a-z][a-zA-Z0-9_.]*)[\'"]/i';
    if (preg_match_all($pattern, $contents, $m)) {
        $keys = array_merge($keys, $m[1]);
    }

    // ($this->t)('..') — вызов через скобки от выражения, PHP-паттерн.
    $paren = '/\(\s*\$this->t\s*\)\s*\(\s*[\'"]([a-z][a-zA-Z0-9_.]*)[\'"]/i';
    if (preg_match_all($paren, $contents, $m)) {
        $keys = array_merge($keys, $m[1]);
    }

    return array_values(array_unique($keys));
}

/**
 * Полные ключи плагинов: `plugin.{slug}.{key}` в PHP, Twig и манифестах.
 *
 * @return list<string>
 */
function extractPluginKeys(string $contents): array
{
    if (preg_match_all('/\b(plugin\.[a-z0-9][a-z0-9-]*\.[a-zA-Z0-9_.]+)\b/', $contents, $m)) {
        return array_values(array_unique($m[1]));
    }

    return [];
}

/** Префиксы конкатенации из PHP: 'status.check_' . $key. */
function extractConcatPrefixesPhp(string $contents): array
{
    $prefixes = [];
    $pattern = '/[\'"]([a-z][a-zA-Z0-9_.]*)[\'"]\s*\.\s*\$[a-zA-Z_]/i';
    if (preg_match_all($pattern, $contents, $m)) {
        $prefixes = $m[1];
    }

    return array_values(array_unique($prefixes));
}

/** Префиксы конкатенации из Twig: 'role.' ~ role. */
function extractConcatPrefixesTwig(string $contents): array
{
    $prefixes = [];
    $pattern = '/[\'"]([a-z][a-zA-Z0-9_.]*)[\'"]\s*~\s*[a-zA-Z_]/i';
    if (preg_match_all($pattern, $contents, $m)) {
        $prefixes = $m[1];
    }

    return array_values(array_unique($prefixes));
}

/** Относительный путь от корня (для вывода). */
function shortPath(string $root, string $file): string
{
    $file = str_replace('\\', '/', $file);
    $root = str_replace('\\', '/', $root);

    return ltrim(substr($file, strlen($root)), '/');
}

/** @return array<string, string> */
function loadLang(string $root, string $locale): array
{
    $messages = [];
    $base = $root . '/app/Lang';

    $path = $base . '/' . $locale . '.php';
    if (is_file($path)) {
        $data = require $path;
        if (is_array($data)) {
            $messages = array_merge($messages, $data);
        }
    }

    $dir = $base . '/' . $locale;
    if (is_dir($dir)) {
        $files = glob($dir . '/*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $part) {
            if (!is_file($part)) {
                continue;
            }
            $data = require $part;
            if (is_array($data)) {
                $messages = array_merge($messages, $data);
            }
        }
    }

    $pluginDirs = glob($root . '/plugins/*/lang', GLOB_ONLYDIR) ?: [];
    sort($pluginDirs, SORT_STRING);
    foreach ($pluginDirs as $pluginDir) {
        $slug = basename(dirname($pluginDir));
        $raw = [];
        $file = $pluginDir . '/' . $locale . '.php';
        if (is_file($file)) {
            $data = require $file;
            if (is_array($data)) {
                $raw = array_merge($raw, $data);
            }
        }
        $subdir = $pluginDir . '/' . $locale;
        if (is_dir($subdir)) {
            $files = glob($subdir . '/*.php') ?: [];
            sort($files, SORT_STRING);
            foreach ($files as $part) {
                $data = require $part;
                if (is_array($data)) {
                    $raw = array_merge($raw, $data);
                }
            }
        }
        foreach ($raw as $key => $value) {
            if (is_string($key) && $key !== '') {
                $messages['plugin.' . $slug . '.' . ltrim($key, '.')] = $value;
            }
        }
    }

    return $messages;
}

/**
 * Есть ли в словаре хоть один полный ключ с данным префиксом.
 */
function isDynamicBasePresent(array $ru, array $en, string $prefix): bool
{
    foreach (array_keys($ru) as $k) {
        if (str_starts_with($k, $prefix)) {
            return true;
        }
    }
    foreach (array_keys($en) as $k) {
        if (str_starts_with($k, $prefix)) {
            return true;
        }
    }

    return false;
}

// Собрать ключи и префиксы конкатенации. Префиксы ('status.check_' . $key,
// 'role.' ~ role) определяются автоматически по факту конкатенации — без
// хардкода, чтобы новый префикс не терялся.
$usedData = collectUsedKeys($root);
$used = $usedData['keys'];
$concatPrefixes = $usedData['prefixes'];

$ru = loadLang($root, 'ru');
$en = loadLang($root, 'en');

// 1. Ключи, используемые в коде, но отсутствующие в обоих словарях.
$missingDefined = [];
$dynamicOK = [];
$dynamicBroken = [];
foreach ($used as $key => $files) {
    // Хардкода нет: префикс — это найденная конкатенация ('...' . $var / '...' ~ var).
    $isDynamic = null;
    if (isset($concatPrefixes[$key])) {
        // Сам ключ является префиксом конкатенации: __('role.' ~ role) даёт
        // префикс 'role.', который и есть «ключ» здесь.
        $isDynamic = $key;
    } else {
        foreach (array_keys($concatPrefixes) as $prefix) {
            if (str_starts_with($key, $prefix)) {
                $isDynamic = $prefix;
                break;
            }
        }
    }

    if ($isDynamic !== null) {
        // Если полный ключ с этим префиксом уже переведён — это обычный ключ,
        // не префикс конкатенации: $this->t('role.admin') — валиден, молчим.
        if (isset($ru[$key]) || isset($en[$key])) {
            continue;
        }

        if (isDynamicBasePresent($ru, $en, $isDynamic)) {
            $dynamicOK[$key] = $files;
        } else {
            $dynamicBroken[$key] = $files;
        }
        continue;
    }

    if (!isset($ru[$key]) && !isset($en[$key])) {
        $missingDefined[$key] = $files;
    }
}
ksort($missingDefined);
ksort($dynamicBroken);
ksort($dynamicOK);

// 2. Расхождение наборов ключей ru/en.
$ruKeys = array_keys($ru);
$enKeys = array_keys($en);
$onlyInEn = array_values(array_diff($enKeys, $ruKeys));
$onlyInRu = array_values(array_diff($ruKeys, $enKeys));

$hasProblems = $missingDefined !== [] || $onlyInEn !== [] || $onlyInRu !== [] || $dynamicBroken !== [];

// Машиночитаемый вывод для CI/-сторонних потребителей.
if ($asJson) {
    $payload = [
        'ok' => !$hasProblems,
        'used_keys' => count($used),
        'ru' => count($ru),
        'en' => count($en),
        'missing' => array_keys($missingDefined),
        'dynamic_ok' => array_keys($dynamicOK),
        'dynamic_broken' => array_keys($dynamicBroken),
        'only_en' => $onlyInEn,
        'only_ru' => $onlyInRu,
    ];
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

    if ($check && $hasProblems) {
        exit(1);
    }

    exit(0);
}

$line = str_repeat('-', 60);

echo $line . "\n";
echo "Используемые ключи в коде: " . count($used) . "\n";
echo "Ключей в ru: " . count($ru) . "\n";
echo "Ключей в en: " . count($en) . "\n";
echo $line . "\n";

if ($missingDefined !== []) {
    echo "\n[!] Ключи, используемые в коде, но НЕ имеющие перевода (нет ни в ru, ни в en):\n";
    foreach ($missingDefined as $key => $files) {
        echo "  - $key\n";
        if ($verbose) {
            foreach (array_slice($files, 0, 5) as $f) {
                echo "      в " . $f . "\n";
            }
        }
    }
}

if ($dynamicOK !== []) {
    echo "\n[i] Динамические префиксы (база ключей переведена, полный ключ собирается в рантайме):\n";
    foreach ($dynamicOK as $key => $files) {
        echo "  - $key\n";
    }
}

if ($dynamicBroken !== []) {
    echo "\n[!] Динамические префиксы БЕЗ переведённой базы (нет ни одного полного ключа в словаре):\n";
    foreach ($dynamicBroken as $key => $files) {
        echo "  - $key\n";
        if ($verbose) {
            foreach (array_slice($files, 0, 5) as $f) {
                echo "      в " . $f . "\n";
            }
        }
    }
}

if ($onlyInEn !== []) {
    echo "\n[!] Ключи есть в en, но нет в ru:\n";
    foreach ($onlyInEn as $key) {
        echo "  - $key\n";
    }
}

if ($onlyInRu !== []) {
    echo "\n[!] Ключи есть в ru, но нет в en:\n";
    foreach ($onlyInRu as $key) {
        echo "  - $key\n";
    }
}

echo "\n";

if (!$hasProblems) {
    echo "OK: все используемые ключи переведены, наборы ru/en совпадают.\n";
} else {
    $total = count($missingDefined) + count($onlyInEn) + count($onlyInRu) + count($dynamicBroken);
    echo "Проблем: $total (нет перевода: " . count($missingDefined)
        . ", динамика без базы: " . count($dynamicBroken)
        . ", только в en: " . count($onlyInEn)
        . ", только в ru: " . count($onlyInRu) . ")\n";
}

if ($check && $hasProblems) {
    exit(1);
}

exit(0);
