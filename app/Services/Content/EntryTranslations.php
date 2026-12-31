<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\EntryQuery;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\Locales;

/**
 * Переводы записи для переключателя языков и hreflang.
 *
 * Список переводов запрашивается один раз на страницу и передаётся
 * в languageLinks() и alternateSeo(); пустой массив — оба блока выключены
 * или тип не переводится.
 */
final class EntryTranslations
{
    public function __construct(private readonly EntryQuery $entryQuery)
    {
    }

    /**
     * Опубликованные переводы записи — один запрос на страницу.
     *
     * @param array<string, mixed> $post
     * @return array<int, array<string, mixed>>
     */
    public function translationsFor(array $post): array
    {
        $switcher = ContentI18n::enabled() && count(ContentI18n::contentLocales()) >= 2;
        if (!$switcher && !ContentI18n::hreflangEnabled()) {
            return [];
        }

        $type = (string) ($post['type'] ?? '');
        if (!ContentI18n::isTranslatableType($type)) {
            return [];
        }

        return $this->entryQuery->translationsForPost($post);
    }

    /**
     * Ссылки переключателя языка для опубликованных переводов записи.
     *
     * @param array<string, mixed> $post
     * @param array<int, array<string, mixed>> $translations
     * @return list<array{locale:string,label:string,url:string,current:bool}>
     */
    public static function languageLinks(array $post, array $translations): array
    {
        if (!ContentI18n::enabled() || count(ContentI18n::contentLocales()) < 2) {
            return [];
        }

        $type = (string) ($post['type'] ?? '');
        if (!ContentI18n::isTranslatableType($type)) {
            return [];
        }

        if (count($translations) < 2) {
            return [];
        }

        $byLocale = [];
        foreach ($translations as $translation) {
            $code = (string) ($translation['locale'] ?? '');
            $slug = (string) ($translation['slug'] ?? '');
            if ($code !== '' && $slug !== '') {
                $byLocale[$code] = $slug;
            }
        }

        $current = Locales::canonical((string) ($post['locale'] ?? '')) ?? ContentLocale::current();
        $links = [];
        foreach (ContentI18n::contentLocales() as $code) {
            if (!isset($byLocale[$code])) {
                continue;
            }
            $links[] = [
                'locale' => $code,
                'label' => Locales::get($code)->nativeName(),
                'url' => EntryTypes::url($type, $byLocale[$code], $code),
                'current' => $code === $current,
            ];
        }

        return count($links) > 1 ? $links : [];
    }

    /**
     * hreflang для опубликованных переводов записи или страницы.
     *
     * @param array<string, mixed> $post
     * @param array<int, array<string, mixed>> $translations
     * @return array{alternates?: array<string, string>, x_default?: string}
     */
    public static function alternateSeo(array $post, array $translations): array
    {
        if (!ContentI18n::hreflangEnabled()) {
            return [];
        }

        if (count($translations) < 2) {
            return [];
        }

        $type = (string) ($post['type'] ?? '');
        $alternates = [];
        foreach ($translations as $translation) {
            $locale = (string) ($translation['locale'] ?? '');
            $slug = (string) ($translation['slug'] ?? '');
            if ($locale === '' || $slug === '') {
                continue;
            }
            $alternates[$locale] = \App\Services\Http\Url::absolute(EntryTypes::url($type, $slug, $locale));
        }
        if ($alternates === []) {
            return [];
        }

        $seo = ['alternates' => $alternates];
        if (ContentI18n::xDefaultEnabled()) {
            $default = ContentI18n::defaultLocale();
            $seo['x_default'] = $alternates[$default] ?? reset($alternates);
        }

        return $seo;
    }
}
