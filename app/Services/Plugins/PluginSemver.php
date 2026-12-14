<?php

declare(strict_types=1);

namespace App\Services\Plugins;

/**
 * Сравнение версий и ограничений для манифеста плагина.
 *
 * Поддерживаются формы `1.2.3`, `^1.2`, `~1.2`, `>=1.2 <2.0`, `*` — по правилам
 * semver: major меняет контракт, minor и patch только добавляют.
 */
final class PluginSemver
{
    /**
     * Разобрать версию в [major, minor, patch] или null.
     *
     * @return array{0:int,1:int,2:int}|null
     */
    public static function parse(string $version): ?array
    {
        $version = trim($version);
        if ($version === '') {
            return null;
        }

        // Суффиксы вида -beta.1 и +build отбрасываем: для совместимости важны числа.
        $version = (string) preg_replace('/[-+].*$/', '', $version);

        if (preg_match('/^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $version, $m) !== 1) {
            return null;
        }

        return [(int) $m[1], (int) ($m[2] ?? 0), (int) ($m[3] ?? 0)];
    }

    /** Сравнить версии: -1, 0 или 1. Неизвестная версия считается 0.0.0. */
    public static function compare(string $a, string $b): int
    {
        $left = self::parse($a) ?? [0, 0, 0];
        $right = self::parse($b) ?? [0, 0, 0];

        for ($i = 0; $i < 3; $i++) {
            if ($left[$i] !== $right[$i]) {
                return $left[$i] <=> $right[$i];
            }
        }

        return 0;
    }

    /** Удовлетворяет ли версия ограничению. */
    public static function satisfies(string $version, string $constraint): bool
    {
        $constraint = trim($constraint);
        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        $parts = preg_split('/[\s,]+/', $constraint) ?: [];

        foreach (array_filter($parts) as $part) {
            if (!self::check($version, $part)) {
                return false;
            }
        }

        return true;
    }

    private static function check(string $version, string $rule): bool
    {
        if (preg_match('/^(\^|~|>=|<=|>|<|=)?\s*(.+)$/', $rule, $m) !== 1) {
            return false;
        }

        $operator = $m[1] !== '' ? $m[1] : '=';
        $expected = trim($m[2]);
        $parsed = self::parse($expected);

        if ($parsed === null) {
            return false;
        }

        [$major, $minor] = $parsed;

        switch ($operator) {
            case '^':
                return self::compare($version, $expected) >= 0
                    && ($major === 0
                        ? self::compare($version, '0.' . ($minor + 1) . '.0') < 0
                        : self::compare($version, ($major + 1) . '.0.0') < 0);
            case '~':
                return self::compare($version, $expected) >= 0
                    && self::compare($version, $major . '.' . ($minor + 1) . '.0') < 0;
            case '>=':
                return self::compare($version, $expected) >= 0;
            case '<=':
                return self::compare($version, $expected) <= 0;
            case '>':
                return self::compare($version, $expected) > 0;
            case '<':
                return self::compare($version, $expected) < 0;
            default:
                return self::compare($version, $expected) === 0;
        }
    }
}
