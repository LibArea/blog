<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Repositories\SettingsLocator;

/**
 * Внешняя ссылка для донатов из профиля автора.
 *
 * Принимается только абсолютный HTTPS-адрес: сайт ведёт по нему наружу,
 * поэтому небезопасные схемы и относительные ссылки запрещены. При включённой
 * настройке host также сверяется с белым списком доменов и их поддоменов.
 */
final class DonationUrl
{
    public const MAX_LENGTH = 500;

    public const ERROR_INVALID = 'invalid';

    public const ERROR_DOMAIN = 'domain_not_allowed';

    /**
     * Проверить и нормализовать значение из формы.
     *
     * Пустая строка допустима и означает снятие ссылки.
     *
     * @param bool|null $allowlistEnabled null — взять из настроек сайта
     * @param list<string>|null $allowedDomains null — взять из настроек сайта
     * @return array{valid: bool, value: ?string, error: ?string}
     */
    public static function validate(
        string $raw,
        ?bool $allowlistEnabled = null,
        ?array $allowedDomains = null
    ): array {
        $url = trim($raw);
        if ($url === '') {
            return ['valid' => true, 'value' => null, 'error' => null];
        }

        if (strlen($url) > self::MAX_LENGTH) {
            return self::invalid(self::ERROR_INVALID);
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return self::invalid(self::ERROR_INVALID);
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return self::invalid(self::ERROR_INVALID);
        }

        $parts = parse_url($url);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'])
            || trim((string) $parts['host']) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return self::invalid(self::ERROR_INVALID);
        }

        $host = self::normalizeHost((string) $parts['host']);
        if ($host === '') {
            return self::invalid(self::ERROR_INVALID);
        }
        $enforceAllowlist = $allowlistEnabled ?? self::allowlistEnabled();
        if ($enforceAllowlist) {
            $domains = $allowedDomains ?? self::allowedDomains();
            if (!self::hostAllowed($host, $domains)) {
                return self::invalid(self::ERROR_DOMAIN);
            }
        }

        return ['valid' => true, 'value' => $url, 'error' => null];
    }

    /** Безопасный URL для вывода в шаблоне; пустая строка, если значение не подходит. */
    public static function display(string $raw): string
    {
        $parsed = self::validate($raw);

        return $parsed['valid'] && $parsed['value'] !== null ? $parsed['value'] : '';
    }

    public static function allowlistEnabled(): bool
    {
        try {
            return SettingsLocator::get()->flag('site.donate_domains_enabled');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    public static function allowedDomains(): array
    {
        try {
            $raw = SettingsLocator::get()->value('site.donate_allowed_domains');
        } catch (\Throwable) {
            return [];
        }

        return self::parseDomains($raw);
    }

    /** Нормализовать textarea настроек в строку «domain, domain». */
    public static function normalizeDomainListInput(string $raw): string
    {
        return implode(', ', self::parseDomains($raw));
    }

    /**
     * Разобрать список доменов из строки или textarea.
     *
     * Допускаются домены, поддомены и префикс «*.», а также полные URL —
     * из них берётся только host. Некорректные значения пропускаются.
     *
     * @return list<string>
     */
    public static function parseDomains(string $raw): array
    {
        $tokens = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            return [];
        }

        $domains = [];
        foreach ($tokens as $token) {
            $token = trim(strtolower($token));
            if ($token === '') {
                continue;
            }
            if (str_contains($token, '://')) {
                $host = parse_url($token, PHP_URL_HOST);
                if (!is_string($host) || $host === '') {
                    continue;
                }
                $token = $host;
            }
            $token = preg_replace('/^\*\./', '', $token) ?? $token;
            $token = rtrim($token, '.');
            $token = self::toAscii($token);
            if (
                $token === ''
                || !str_contains($token, '.')
                || filter_var($token, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            ) {
                continue;
            }
            if (!in_array($token, $domains, true)) {
                $domains[] = $token;
            }
        }

        return $domains;
    }

    /**
     * Разрешён ли host: точное совпадение или поддомен указанного домена.
     *
     * @param list<string> $domains
     */
    public static function hostAllowed(string $host, array $domains): bool
    {
        $host = self::normalizeHost($host);
        if ($host === '' || $domains === []) {
            return false;
        }

        foreach ($domains as $domain) {
            $domain = self::normalizeHost((string) $domain);
            if ($domain === '') {
                continue;
            }
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeHost(string $host): string
    {
        return self::toAscii(strtolower(trim($host)));
    }

    private static function toAscii(string $host): string
    {
        if ($host === '') {
            return '';
        }
        if (function_exists('idn_to_ascii')) {
            try {
                $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                if (is_string($ascii) && $ascii !== '') {
                    return strtolower($ascii);
                }
            } catch (\Throwable) {
                // Некорректный IDN — проверим исходное значение обычным способом.
            }
        }

        return $host;
    }

    /** @return array{valid: false, value: null, error: string} */
    private static function invalid(string $error): array
    {
        return ['valid' => false, 'value' => null, 'error' => $error];
    }
}
