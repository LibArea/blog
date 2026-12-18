<?php

declare(strict_types=1);

/**
 * Проверка: контроллеры читают запрос через $this->request() и не дублируют CSRF.
 *
 * Правило (см. docs/architecture.md «Контроллеры»):
 * - в app/Controllers нельзя обращаться к суперглобалам $_POST, $_GET,
 *   $_REQUEST, $_COOKIE, $_FILES, $_SERVER — только методы запроса Hleb
 *   (post(), get(), getFiles(), server(), getMethod(), getUri(), getHeaderLine());
 * - изменяющие запросы проверяет ControllerEvent::before, поэтому ручные
 *   вызовы Csrf::validate() в контроллерах не нужны (исключение — /webmention,
 *   у которого своя проверка источника и он не использует Csrf).
 *
 *   php bin/check-controller-request.php            # показ проблем
 *   php bin/check-controller-request.php --check    # CI: ненулевой код при проблемах
 */

$root = dirname(__DIR__);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$ci = in_array('--check', $argv, true);
$dir = $root . '/app/Controllers';
$superglobals = ['$_POST', '$_GET', '$_REQUEST', '$_COOKIE', '$_FILES', '$_SERVER'];
$violations = [];

if (!is_dir($dir)) {
    fwrite(STDERR, "Каталог app/Controllers не найден.\n");
    exit($ci ? 1 : 0);
}

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    $path = $file->getPathname();
    $content = file_get_contents($path);
    if ($content === false) {
        continue;
    }

    $relative = str_replace($root . DIRECTORY_SEPARATOR, '', $path);
    $tokens = token_get_all($content);
    $clean = '';

    foreach ($tokens as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $clean .= str_repeat("\n", substr_count($token[1], "\n"));
                continue;
            }
            $clean .= $token[1];
            if ($token[0] === T_VARIABLE && in_array($token[1], $superglobals, true)) {
                $violations[] = sprintf('%s:%d: суперглобал %s', $relative, $token[2], $token[1]);
            }
            continue;
        }
        $clean .= $token;
    }

    if (preg_match_all('/Csrf::validate\s*\(/', $clean, $matches, PREG_OFFSET_CAPTURE) > 0) {
        foreach ($matches[0] as [$match, $offset]) {
            $line = substr_count(substr($clean, 0, (int) $offset), "\n") + 1;
            $violations[] = sprintf('%s:%d: дублирующая проверка %s', $relative, $line, 'Csrf::validate()');
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "Контроллеры используют суперглобалы или дублируют CSRF (см. docs/architecture.md «Контроллеры»):\n");
    foreach ($violations as $violation) {
        fwrite(STDERR, '  ' . $violation . "\n");
    }
    exit($ci ? 1 : 0);
}

fwrite(STDOUT, "OK: app/Controllers читает запрос через \$this->request() и не дублирует CSRF\n");
exit(0);
