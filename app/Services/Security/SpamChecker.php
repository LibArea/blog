<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Services\Settings\TypedSettings;

/**
 * Эвристики антиспама для комментариев.
 *
 * Режимы: off — не проверяем; soft — подозрительное уходит на модерацию;
 * strict — подозрительное сразу помечается спамом. Капча и лимит частоты
 * остаются отдельными проверками.
 */
final class SpamChecker
{
    public const MODES = ['off', 'soft', 'strict'];

    public const HAM = 'ham';
    public const PENDING = 'pending';
    public const SPAM = 'spam';

    public function __construct(
        private readonly TypedSettings $settings,
    ) {
    }

    public function mode(): string
    {
        $mode = $this->settings->value('antispam.mode');

        return in_array($mode, self::MODES, true) ? $mode : 'soft';
    }

    /**
     * Проверка с настройками сайта.
     *
     * @param array{content: string, is_guest: bool, seconds: int|null, honeypot: string, links: int} $ctx
     * @return array{verdict: 'ham'|'pending'|'spam', reason: string}
     */
    public function check(array $ctx): array
    {
        return self::evaluate($ctx + [
            'mode' => $this->mode(),
            'honeypot_enabled' => $this->settings->flag('antispam.honeypot'),
            'min_seconds' => $this->settings->number('antispam.min_seconds', 0, 60),
            'max_links' => $this->settings->number('antispam.max_links', 0, 20),
            'stopwords' => $this->settings->value('antispam.stopwords'),
        ]);
    }

    /**
     * Чистая проверка: все параметры приходят в контексте.
     *
     * @param array<string, mixed> $ctx
     * @return array{verdict: 'ham'|'pending'|'spam', reason: string}
     */
    public static function evaluate(array $ctx): array
    {
        $mode = (string) ($ctx['mode'] ?? 'soft');
        if (!in_array($mode, self::MODES, true)) {
            $mode = 'soft';
        }
        if ($mode === 'off') {
            return ['verdict' => self::HAM, 'reason' => 'off'];
        }

        $suspicious = $mode === 'strict' ? self::SPAM : self::PENDING;

        if (($ctx['honeypot_enabled'] ?? true) && trim((string) ($ctx['honeypot'] ?? '')) !== '') {
            return ['verdict' => self::SPAM, 'reason' => 'honeypot'];
        }

        // Гость должен потратить на форму хотя бы пару секунд.
        if (($ctx['is_guest'] ?? true)) {
            $minSeconds = (int) ($ctx['min_seconds'] ?? 0);
            $seconds = $ctx['seconds'] ?? null;
            if ($minSeconds > 0 && $seconds === null) {
                return ['verdict' => $suspicious, 'reason' => 'no_timestamp'];
            }
            if ($minSeconds > 0 && is_int($seconds) && $seconds < $minSeconds) {
                return ['verdict' => $suspicious, 'reason' => 'too_fast'];
            }
        }

        $maxLinks = (int) ($ctx['max_links'] ?? 0);
        if ($maxLinks >= 0 && (int) ($ctx['links'] ?? 0) > $maxLinks) {
            return ['verdict' => $suspicious, 'reason' => 'links'];
        }

        if (self::matchedStopword((string) ($ctx['content'] ?? ''), (string) ($ctx['stopwords'] ?? '')) !== null) {
            return ['verdict' => $mode === 'strict' ? self::SPAM : self::PENDING, 'reason' => 'stopword'];
        }

        return ['verdict' => self::HAM, 'reason' => 'ok'];
    }

    /** Сколько ссылок в тексте (http/https и www). */
    public static function linkCount(string $content): int
    {
        preg_match_all('~https?://|www\.~iu', $content, $matches);

        return count($matches[0]);
    }

    /** Первое стоп-слово, найденное в тексте, или null. */
    public static function matchedStopword(string $content, string $stopwords): ?string
    {
        $lines = preg_split('/\R/u', $stopwords) ?: [];
        $haystack = function_exists('mb_strtolower') ? mb_strtolower($content, 'UTF-8') : strtolower($content);

        foreach ($lines as $line) {
            $word = trim(function_exists('mb_strtolower') ? mb_strtolower($line, 'UTF-8') : strtolower($line));
            if ($word === '') {
                continue;
            }
            if (str_contains($haystack, $word)) {
                return $word;
            }
        }

        return null;
    }
}
