<?php

declare(strict_types=1);

namespace App\Services\Import;

use RuntimeException;

/**
 * Разбор экспортного файла WordPress (WXR, RSS 2.0 с расширениями WordPress).
 *
 * Файл читается через DOMDocument с запретом сети и DOCTYPE: внешние сущности
 * не загружаются, поэтому XXE невозможен.
 */
final class WordPressWxr
{
    /** Максимальный размер файла, который готовы разобрать, байты. */
    public const MAX_BYTES = 64 * 1024 * 1024;

    /**
     * @return array{
     *   site: string,
     *   categories: array<string, string>,
     *   tags: array<string, string>,
     *   posts: list<array<string, mixed>>
     * }
     */
    public static function parseFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Файл экспорта недоступен.');
        }
        if ((int) filesize($path) > self::MAX_BYTES) {
            throw new RuntimeException('Файл экспорта больше 64 МБ.');
        }

        $xml = (string) file_get_contents($path);
        if ($xml === '') {
            throw new RuntimeException('Файл экспорта пуст.');
        }

        return self::parse($xml);
    }

    /**
     * @return array{
     *   site: string,
     *   categories: array<string, string>,
     *   tags: array<string, string>,
     *   posts: list<array<string, mixed>>
     * }
     */
    public static function parse(string $xml): array
    {
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('Файл содержит DOCTYPE — импорт отклонён.');
        }

        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok || $doc->documentElement === null) {
            throw new RuntimeException('Не удалось разобрать XML экспорта.');
        }

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('wp', 'http://wordpress.org/export/1.2/');
        $xp->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');
        $xp->registerNamespace('excerpt', 'http://wordpress.org/export/1.2/excerpt/');
        $xp->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');

        $site = trim((string) $xp->evaluate('string(/rss/channel/title)'));
        $categories = [];
        $tags = [];

        foreach ($xp->query('/rss/channel/wp:category') ?: [] as $node) {
            $slug = trim((string) $xp->evaluate('string(wp:category_nicename)', $node));
            $name = trim((string) $xp->evaluate('string(wp:cat_name)', $node));
            if ($slug !== '' && $name !== '') {
                $categories[$slug] = $name;
            }
        }
        foreach ($xp->query('/rss/channel/wp:tag') ?: [] as $node) {
            $slug = trim((string) $xp->evaluate('string(wp:tag_slug)', $node));
            $name = trim((string) $xp->evaluate('string(wp:tag_name)', $node));
            if ($slug !== '' && $name !== '') {
                $tags[$slug] = $name;
            }
        }

        $posts = [];
        foreach ($xp->query('/rss/channel/item') ?: [] as $item) {
            $type = trim((string) $xp->evaluate('string(wp:post_type)', $item));
            if (!in_array($type, ['post', 'page'], true)) {
                continue;
            }

            $postSlug = trim((string) $xp->evaluate('string(wp:post_name)', $item));
            $title = trim((string) $xp->evaluate('string(title)', $item));
            $content = (string) $xp->evaluate('string(content:encoded)', $item);
            $excerpt = (string) $xp->evaluate('string(excerpt:encoded)', $item);

            $postCategories = [];
            $postTags = [];
            foreach ($xp->query('category', $item) ?: [] as $cat) {
                if (!$cat instanceof \DOMElement) {
                    continue;
                }
                $domain = $cat->getAttribute('domain');
                $nicename = trim($cat->getAttribute('nicename'));
                $label = trim($cat->textContent);
                if ($domain === 'category' && ($nicename !== '' || $label !== '')) {
                    $postCategories[$nicename !== '' ? $nicename : $label] = $label !== '' ? $label : $nicename;
                } elseif ($domain === 'post_tag' && ($nicename !== '' || $label !== '')) {
                    $postTags[$nicename !== '' ? $nicename : $label] = $label !== '' ? $label : $nicename;
                }
            }

            $comments = [];
            foreach ($xp->query('wp:comment', $item) ?: [] as $comment) {
                $commentType = trim((string) $xp->evaluate('string(wp:comment_type)', $comment));
                if ($commentType !== '' && $commentType !== 'comment') {
                    continue;
                }
                $comments[] = [
                    'wp_id' => (int) $xp->evaluate('string(wp:comment_id)', $comment),
                    'parent' => (int) $xp->evaluate('string(wp:comment_parent)', $comment),
                    'author' => trim((string) $xp->evaluate('string(wp:comment_author)', $comment)),
                    'email' => trim((string) $xp->evaluate('string(wp:comment_author_email)', $comment)),
                    'content' => (string) $xp->evaluate('string(wp:comment_content)', $comment),
                    'approved' => trim((string) $xp->evaluate('string(wp:comment_approved)', $comment)),
                    'date' => trim((string) $xp->evaluate('string(wp:comment_date)', $comment)),
                ];
            }

            $posts[] = [
                'wp_id' => (int) $xp->evaluate('string(wp:post_id)', $item),
                'type' => $type,
                'status' => trim((string) $xp->evaluate('string(wp:status)', $item)),
                'title' => $title,
                'slug' => $postSlug,
                'content' => $content,
                'excerpt' => $excerpt,
                'date' => trim((string) $xp->evaluate('string(wp:post_date)', $item)),
                'author' => trim((string) $xp->evaluate('string(dc:creator)', $item)),
                // Признак ограничения доступа: сам пароль не храним и не переносим.
                'password_protected' => trim((string) $xp->evaluate('string(wp:post_password)', $item)) !== '',
                'categories' => $postCategories,
                'tags' => $postTags,
                'comments' => $comments,
            ];
        }

        return [
            'site' => $site,
            'categories' => $categories,
            'tags' => $tags,
            'posts' => $posts,
        ];
    }
}
