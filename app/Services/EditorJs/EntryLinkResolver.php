<?php

declare(strict_types=1);

namespace App\Services\EditorJs;

use App\Models\EntryContent;
use App\Models\EntryQuery;
use App\Services\Content\EntryAccess;
use App\Services\Hooks\HookManager;
use App\Services\Http\Url;
use App\Services\I18n\ContentLocale;
use App\Services\Images\ImageProcessor;

/**
 * Распознаёт ссылку на статью блога и готовит данные карточки для редактора.
 *
 * Принимает относительный путь, полный адрес своего сайта или slug. Язык
 * берётся из языкового префикса пути, а для адреса без префикса — текущий
 * язык контента. Наружу отдаются только опубликованные публичные записи.
 */
final class EntryLinkResolver
{
    public function __construct(
        private readonly EntryQuery $entryQuery,
        private readonly HookManager $hooks,
    ) {
    }

    /**
     * @return array{post_id:int,url:string,title:string,excerpt:string,image:string}|null
     */
    public function resolve(string $input): ?array
    {
        $parsed = self::parse($input);
        if ($parsed === null) {
            return null;
        }

        $post = $this->entryQuery->findPublishedPostForLink($parsed['slug'], $parsed['locale']);
        if ($post === null) {
            return null;
        }

        return $this->payload($post);
    }

    /**
     * Разобрать ссылку на внутреннюю статью: вернуть slug и язык.
     *
     * @return array{slug:string,locale:?string}|null
     */
    public static function parse(string $input): ?array
    {
        $raw = trim($input);
        if ($raw === '' || strlen($raw) > 2048) {
            return null;
        }

        $raw = htmlspecialchars_decode($raw, ENT_QUOTES);
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1 || preg_match('#^/[/\\\\]#', $raw) === 1) {
            return null;
        }

        $absolute = preg_match('#^https?://#i', $raw) === 1;
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $raw) === 1 && !$absolute) {
            return null;
        }

        if ($absolute) {
            $parts = parse_url($raw);
            if (!is_array($parts) || empty($parts['host'])) {
                return null;
            }

            $host = strtolower((string) $parts['host']);
            $baseHost = strtolower((string) parse_url(Url::base(), PHP_URL_HOST));
            if ($baseHost !== '' && $host !== $baseHost) {
                return null;
            }

            $path = (string) ($parts['path'] ?? '');
        } elseif (str_starts_with($raw, '/')) {
            $path = (string) (parse_url($raw, PHP_URL_PATH) ?? '');
        } elseif (preg_match('#^[A-Za-z0-9._~%\-]+$#', $raw) === 1) {
            $path = '/' . $raw;
        } else {
            return null;
        }

        $parsed = ContentLocale::parsePath($path);
        $locale = $parsed['locale'] ?? ContentLocale::current();
        $pathOnly = (string) (parse_url((string) $parsed['path'], PHP_URL_PATH) ?? '');
        $pathOnly = '/' . trim($pathOnly, '/');

        // Адрес сверяем с маршрутами публичных типов в порядке приоритета:
        // /{slug}, /questions/{slug} и т.п. Языковой префикс уже снят выше.
        foreach (\App\Services\Content\EntryTypes::routable() as $type => $config) {
            $route = trim((string) ($config['route'] ?? ''));
            if ($route === '' || !str_contains($route, '{slug}')) {
                continue;
            }
            $pattern = '#^' . str_replace('\{slug\}', '([^/]+)', preg_quote(rtrim($route, '/'), '#')) . '/?$#u';
            if (preg_match($pattern, $pathOnly, $matches) === 1) {
                $slug = trim(rawurldecode($matches[1]), '/');
                if ($slug !== '') {
                    return ['slug' => $slug, 'locale' => $locale !== '' ? $locale : null];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{post_id:int,url:string,title:string,excerpt:string,image:string}|null
     */
    private function payload(array $post): ?array
    {
        $id = (int) ($post['id'] ?? 0);
        $slug = trim((string) ($post['slug'] ?? ''));
        $title = trim((string) ($post['title'] ?? ''));

        if ($id < 1 || $slug === '' || $title === '') {
            return null;
        }

        $locale = trim((string) ($post['locale'] ?? ''));
        $image = trim((string) ($post['cover_path'] ?? ''));
        if ($image === '' && !EntryAccess::requiresPurchase($post)) {
            $image = trim((string) (EntryContent::firstContentImage((string) ($post['content_json'] ?? '')) ?? ''));
        }

        return [
            'post_id' => $id,
            'url' => \App\Services\Content\EntryTypes::url(
                (string) ($post['type'] ?? 'post'),
                $slug,
                $locale !== '' ? $locale : null
            ),
            'title' => $title,
            'excerpt' => EntryContent::cardExcerpt($post, null, $this->hooks),
            'image' => $image !== '' ? ImageProcessor::variantPath($image, 640) : '',
        ];
    }
}
