<?php

declare(strict_types=1);

namespace App\Services\System;

/**
 * Межпроцессный запрет записи вне восстанавливаемой БД.
 *
 * Обычные HTTP-запросы изменения и фоновые CLI-задачи держат shared-lock
 * на файле в storage/. Обновление и восстановление берут exclusive-lock:
 * дожидаются активных операций и не пускают новые записи до конца снимка.
 */
final class WriteGate
{
    /** @var resource|null */
    private static $handle = null;

    private static bool $shared = false;

    private static int $exclusiveDepth = 0;

    private static function path(string $root): string
    {
        return rtrim($root, '/\\') . '/storage/.write-gate.lock';
    }

    public static function acquireShared(string $root): bool
    {
        if (self::$exclusiveDepth > 0 || self::$shared) {
            return true;
        }
        $handle = @fopen(self::path($root), 'c');
        if ($handle === false) {
            return false;
        }
        if (!@flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        self::$handle = $handle;
        self::$shared = true;

        return true;
    }

    public static function releaseShared(): void
    {
        if (!self::$shared || !is_resource(self::$handle)) {
            return;
        }
        @flock(self::$handle, LOCK_UN);
        fclose(self::$handle);
        self::$handle = null;
        self::$shared = false;
    }

    public static function acquireExclusive(string $root, int $timeoutSeconds = 60): bool
    {
        if (self::$exclusiveDepth > 0) {
            self::$exclusiveDepth++;

            return true;
        }
        if (self::$shared) {
            self::releaseShared();
        }
        $handle = @fopen(self::path($root), 'c');
        if ($handle === false) {
            return false;
        }
        $deadline = microtime(true) + max(0, $timeoutSeconds);
        do {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                self::$handle = $handle;
                self::$exclusiveDepth = 1;

                return true;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(50000);
        } while (true);
        fclose($handle);

        return false;
    }

    public static function releaseExclusive(): void
    {
        if (self::$exclusiveDepth < 1) {
            return;
        }
        self::$exclusiveDepth--;
        if (self::$exclusiveDepth === 0 && is_resource(self::$handle)) {
            @flock(self::$handle, LOCK_UN);
            fclose(self::$handle);
            self::$handle = null;
        }
    }
}
