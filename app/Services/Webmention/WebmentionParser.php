<?php

declare(strict_types=1);

namespace App\Services\Webmention;

/**
 * Разбор HTML источника: ссылка на target и метаданные microformats2.
 */
final class WebmentionParser
{
    /** Содержит ли страница ссылку на target (без учёта якоря)? */
    public function pageLinksTo(string $html, string $target): bool
    {
        $needle = rawurldecode($target);
        if ($needle === '') {
            return false;
        }
        $stripped = (string) preg_replace('/#.*$/', '', $needle);
        $path = (string) parse_url($stripped, PHP_URL_PATH);

        foreach (array_unique([$needle, $stripped, $path, htmlspecialchars($stripped, ENT_QUOTES)]) as $candidate) {
            if ($candidate !== '' && str_contains($html, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Извлечь тип и метаданные упоминания по microformats2.
     *
     * @return array{type:string, author_name:?string, author_url:?string, content_text:?string}
     */
    public function extractMeta(string $html, string $source, string $target): array
    {
        if (!class_exists(\DOMDocument::class)) {
            return ['type' => 'mention', 'author_name' => null, 'author_url' => null, 'content_text' => null];
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $type = 'mention';
        $xp = new \DOMXPath($doc);

        // rel-* ссылки указывают на тип взаимодействия.
        $relLinks = $xp->query('//a[contains(@rel,"in-reply-to")]|//a[contains(@rel,"u-like-of")]|//a[contains(@rel,"u-repost-of")]|//a[contains(@rel,"u-bookmark-of")]|//a[contains(@rel,"u-favorite-of")]');

        foreach ($relLinks === false ? [] : $relLinks as $a) {
            if (!$a instanceof \DOMElement) {
                continue;
            }
            $href = trim((string) $a->getAttribute('href'));
            if ($href === '' || !$this->hrefTargets($href, $source, $target)) {
                continue;
            }
            $rel = (string) $a->getAttribute('rel');
            $type = match (true) {
                str_contains($rel, 'in-reply-to') => 'reply',
                str_contains($rel, 'u-like-of') => 'like',
                str_contains($rel, 'u-repost-of') => 'repost',
                str_contains($rel, 'u-bookmark-of') => 'bookmark',
                default => 'mention',
            };
            break;
        }

        $authorName = $this->firstOf($xp, '//*[contains(@class,"p-name")][1]', '//h1[1]', '//h2[1]');
        $authorUrl = $this->firstOf($xp, '//a[contains(@class,"u-url")][1]');
        $content = $this->firstOf($xp, '//*[contains(@class,"e-content")][1]', '//article[1]', '//p[1]');

        $authorName = $authorName !== '' ? mb_substr(trim($authorName), 0, 150) : null;
        $authorUrl = $authorUrl !== '' ? mb_substr(trim($authorUrl), 0, 500) : null;
        $content = $content !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($content)) ?? ''), 0, 1000) : null;

        return [
            'type' => $type,
            'author_name' => $authorName,
            'author_url' => $authorUrl,
            'content_text' => $content,
        ];
    }

    /** Ведёт ли href (абсолютный или относительный к source) на target. */
    private function hrefTargets(string $href, string $source, string $target): bool
    {
        $absolute = WebmentionUrl::normalize(WebmentionUrl::resolve($source, $href));
        $wanted = WebmentionUrl::normalize($target);

        if ($absolute === '' || $wanted === '') {
            return false;
        }

        $a = (array) parse_url($absolute);
        $b = (array) parse_url($wanted);

        if (strcasecmp((string) ($a['host'] ?? ''), (string) ($b['host'] ?? '')) !== 0) {
            return false;
        }

        $pathA = rtrim((string) ($a['path'] ?? '/'), '/');
        $pathB = rtrim((string) ($b['path'] ?? '/'), '/');

        return ($pathA === '' ? '/' : $pathA) === ($pathB === '' ? '/' : $pathB);
    }

    private function firstOf(\DOMXPath $xp, string ...$queries): string
    {
        foreach ($queries as $q) {
            $nodes = $xp->query($q);
            $node = $nodes === false ? null : $nodes->item(0);
            if ($node !== null) {
                return trim((string) $node->textContent);
            }
        }

        return '';
    }
}
