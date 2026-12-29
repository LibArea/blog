<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Bootstrap\BaseContainer;
use App\Services\Auth\AuthService;
use App\Services\Content\EntryTypes;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\LocaleFormatter;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use App\Services\Settings\TypedSettings;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Регистрирует глобальные функции Twig-тем:
 *
 *   setting('site.name', 'default')  — настройка из БД
 *   config('app.name', 'default')    — настройка фреймворка
 *   app_name()                        — название сайта
 *   registration_enabled()            — включена ли регистрация
 *   asset('css/site.css')             — URL файла из public/assets/
 *   asset_version('css/site.css')     — версия по mtime для кеша
 *   image_path(path, 480)             — URL нужного размера (WebP-вариант)
 *   image_srcset(path)                — srcset со всеми вариантами
 *   auth.check() / auth.id() / auth.isAdmin() / auth.isModerator()
 *   get_flash('key')                  — флеш-сообщение
 *   do_action('footer.end')           — выполнить действие (хук-точка расширения)
 *   apply_filters('entry.title', ...)  — прогнать значение через фильтры
 */
final class MyBlogTwigExtension extends AbstractExtension implements GlobalsInterface
{
    /** @var TranslatorService|null */
    private static ?TranslatorService $translator = null;

    public function __construct(private readonly ?TypedSettings $settings = null)
    {
    }

    private function typedSettings(): TypedSettings
    {
        return $this->settings ?? BaseContainer::instance()->typedSettings();
    }

    public static function translator(): TranslatorService
    {
        return self::$translator ??= new TranslatorService();
    }

    /**
     * Глобальные переменные шаблонов.
     *
     * `auth` объявлен переменной, чтобы в шаблонах работало `auth.check()`
     * и `auth.user()`: Twig трактует `auth.check()` как обращение к свойству
     * переменной, а не как вызов одноимённой функции.
     *
     * @return array<string, mixed>
     */
    public function getGlobals(): array
    {
        $contentLocale = ContentLocale::current();

        return [
            'auth' => self::authService(),
            'current_locale' => self::translator()->locale(),
            'content_locale' => $contentLocale,
            'content_locale_intl' => Locales::get($contentLocale)->intl(),
            'supported_locales' => self::translator()->supported(),
            'locale_options' => Locales::options(),
        ];
    }

    public static function authService(): AuthService
    {
        return BaseContainer::instance()->auth();
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('highlight', [self::class, 'highlight'], ['is_safe' => ['html']]),
            new TwigFilter('json_script', [self::class, 'jsonScript'], ['is_safe' => ['html']]),
            // Локализованная дата в шаблонах: {{ post.published_at|date_locale('long') }}.
            new TwigFilter('date_locale', static function (mixed $value, string $style = 'short_time', ?string $locale = null): string {
                return \App\Services\I18n\DateFormatter::format(
                    $value,
                    $style,
                    $locale ?? \App\Services\I18n\TranslatorService::instance()->locale()
                );
            }),
            new TwigFilter('format_number', static function (mixed $value, int $decimals = 0, ?string $locale = null): string {
                return LocaleFormatter::number(
                    is_numeric($value) ? (float) $value : 0.0,
                    $decimals,
                    $locale ?? TranslatorService::instance()->locale()
                );
            }),
            new TwigFilter('format_currency', static function (mixed $amountMinor, string $currency, ?string $locale = null): string {
                return LocaleFormatter::currency(
                    (int) $amountMinor,
                    $currency,
                    $locale ?? TranslatorService::instance()->locale()
                );
            }),
        ];
    }

    /**
     * JSON для вставки внутрь <script type="application/json">.
     *
     * Строка с JSON перекодируется, а символы <, >, &, кавычки заменяются
     * на \u003C и т.п. Поэтому последовательность </script> в данных
     * не разрывает тег и не превращается в исполняемый код.
     */
    public static function jsonScript(mixed $value): string
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : null;
        }

        $json = json_encode(
            $value,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $json === false ? 'null' : $json;
    }

    /**
     * Подсветка поисковых совпадений: текст экранируется, найденные слова
     * оборачиваются в <mark>. Возвращает безопасный HTML.
     */
    public static function highlight(?string $text, ?string $query): string
    {
        $escaped = htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $words = preg_split('/\s+/u', trim((string) $query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_unique(array_filter(
            $words,
            static fn (string $word): bool => mb_strlen($word) >= 2
        )));
        $words = array_slice($words, 0, 8);

        if ($words === []) {
            return $escaped;
        }

        $parts = [];
        foreach ($words as $word) {
            // Слово экранируется так же, как текст, иначе кавычки не совпадут.
            $parts[] = preg_quote(
                htmlspecialchars(mb_substr($word, 0, 50), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                '/'
            );
        }

        $result = preg_replace('/(' . implode('|', $parts) . ')/iu', '<mark>$1</mark>', $escaped);

        return $result ?? $escaped;
    }

    public function getFunctions(): array
    {
        $settings = $this->typedSettings();

        return [
            new TwigFunction('setting', static fn (string $key, mixed $default = null) => $settings->get($key, $default)),
            new TwigFunction('config', static fn (string $key, mixed $default = null) => BaseContainer::instance()->runtimeConfig()->main($key) ?? $default),
            new TwigFunction('app_name', static fn (): string => app_name()),
            new TwigFunction('registration_enabled', static fn () => $settings->bool('site.registration_enabled')),
            // Доступные провайдеры внешнего входа: id и переведённое название.
            new TwigFunction('oauth_providers', static function (): array {
                $items = [];
                foreach (\App\Services\OAuth\OAuthRegistry::enabled() as $provider) {
                    $items[] = [
                        'id' => $provider->id(),
                        'label' => self::translator()->t($provider->label()),
                    ];
                }

                return $items;
            }),
            new TwigFunction('asset', static fn (string $path) => '/assets/' . ltrim($path, '/')),
            // Право типа записи: шаблоны админки проверяют auth.can(type_capability('post')).
            new TwigFunction('privacy_page', static fn (): ?array => \App\Services\Admin\LegalPages::privacyPage()),
            new TwigFunction('consent_needed', static fn (): bool => \App\Services\Consent\Consent::needed()),
            new TwigFunction('role_label', static fn (string $role): string => \App\Services\Security\RoleRegistry::label($role)),
            new TwigFunction('type_capability', static fn (string $type): string => EntryTypes::capability($type)),
            new TwigFunction('can_create_type', static function (string $type): bool {
                $auth = self::authService();
                $userId = $auth->id();

                return $userId !== null && \App\Services\Security\ContentPolicy::canCreateType($type, $userId, $auth->user());
            }),
            new TwigFunction('admin_types', static fn (): array => EntryTypes::adminTypes()),
            // Статика активной темы: themes/{slug}/assets; при отсутствии файла —
            // из базовой темы, затем из общих public/assets.
            new TwigFunction('theme_asset', static function (string $path): string {
                $path = ltrim($path, '/');
                $themes = BaseContainer::instance()->themes();

                // Цепочка наследования темы, затем базовая тема и общие файлы.
                foreach ($themes->chain($themes->active()) as $slug) {
                    $file = $themes->path($slug) . '/assets/' . $path;

                    if (is_file($file)) {
                        return '/theme-asset?s=' . rawurlencode($slug)
                            . '&f=' . rawurlencode($path) . '&v=' . filemtime($file);
                    }
                }

                return '/assets/' . $path;
            }),
            // Данные для боковой колонки темы: категории и месяцы архива.
            new TwigFunction('categories_list', static function (): array {
                static $cache = null;

                return $cache ??= BaseContainer::instance()->taxonomy()->all(\App\Models\Taxonomy::CATEGORY);
            }),
            new TwigFunction('first_page', static function (): ?array {
                static $cache = null;
                static $loaded = false;
                if (!$loaded) {
                    $loaded = true;
                    $cache = BaseContainer::instance()->entryQuery()->firstPage();
                }

                return $cache;
            }),
            new TwigFunction('archive_months', static function (): array {
                static $cache = null;

                return $cache ??= BaseContainer::instance()->entryQuery()->archiveMonths(
                    \App\Services\Feed\FeedVisibility::condition(
                        \App\Services\Feed\FeedVisibility::viewer(),
                        \App\Services\Feed\FeedVisibility::SCOPE_ARCHIVE
                    )
                );
            }),
            new TwigFunction('latest_comments', static function (int $limit = 10): array {
                static $cache = null;

                return $cache ??= BaseContainer::instance()->comment()->latestApproved($limit);
            }),
            // Статика плагина: plugin_asset('frontend-posts', 'js/modules/app.js')
            // поддерживает вложенные подпапки внутри assets и добавляет ?v=filemtime.
            new TwigFunction('plugin_asset', static function (string $slug, string $file): string {
                $manifest = BaseContainer::instance()->plugins()->manifest($slug);

                return \App\Services\Plugins\PluginAssets::url($slug, $file, $manifest);
            }),
            // Пункты меню административной панели из манифестов активных плагинов.
            // Показываем только те, на которые у роли есть право.
            new TwigFunction('plugin_admin_menu', static function (): array {
                $path = parse_url(\App\Services\Http\Url::current(), PHP_URL_PATH);
                $auth = self::authService();
                $menu = BaseContainer::instance()->plugins()->adminMenu(is_string($path) ? $path : '/');

                return array_values(array_filter(
                    $menu,
                    static fn (array $item): bool => $auth->can($item['capability'])
                ));
            }),
            // Метаданные записи из таблицы post_meta: post_meta(post.id, 'key', default).
            new TwigFunction('post_meta', static function (int $postId, string $key, mixed $default = null): mixed {
                if ($postId < 1) {
                    return $default;
                }

                return BaseContainer::instance()->entryMeta()->get($postId, $key, $default);
            }),
            new TwigFunction('asset_version', static function (string $path): int {
                $file = dirname(__DIR__, 3) . '/public/assets/' . ltrim($path, '/');
                return is_file($file) ? (int) filemtime($file) : 0;
            }),
            new TwigFunction('image_path', static fn (string $path, int $width = 1600) => \App\Services\Images\ImageProcessor::variantPath($path, $width)),
            new TwigFunction('image_srcset', static fn (string $path) => \App\Services\Images\ImageProcessor::srcset($path)),
            new TwigFunction('image_size', static fn (string $path, int $width = 1600) => \App\Services\Images\ImageProcessor::variantSize($path, $width)),
            new TwigFunction('owner_avatar', static function (): ?string {
                static $loaded = false;
                static $path = null;
                if (!$loaded) {
                    $loaded = true;
                    $path = BaseContainer::instance()->userQuery()->ownerAvatarPath();
                }

                return $path;
            }),
            new TwigFunction('auth', static fn (): AuthService => self::authService()),
            new TwigFunction('__', static fn (string $key, array $params = []) => self::translator()->t($key, $params)),
            new TwigFunction('n', static fn (string $key, int $count, array $params = []) => self::translator()->n($key, $count, $params)),
            new TwigFunction('t', static fn (string $key, array $params = []) => self::translator()->t($key, $params)),
            new TwigFunction('menu_items', static function (): array {
                static $raw = null;
                if ($raw === null) {
                    try {
                        $raw = array_map(static fn (array $row): array => [
                            'label' => (string) $row['label'],
                            'url' => \App\Models\MenuItem::safeUrl((string) $row['url']),
                            'target' => (string) ($row['target'] ?? '_self'),
                        ], BaseContainer::instance()->menuItem()->visible());
                    } catch (\Throwable) {
                        $raw = [];
                    }
                }

                $items = BaseContainer::instance()->hooks()->applyFilters(
                    \App\Services\Hooks\Hooks::FILTER_NAV_ITEMS,
                    $raw
                );
                if (!is_array($items)) {
                    return $raw;
                }

                $result = [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $label = trim((string) ($item['label'] ?? ''));
                    $url = trim((string) ($item['url'] ?? ''));
                    if ($label === '' || $url === '') {
                        continue;
                    }
                    $result[] = [
                        'label' => $label,
                        'url' => \App\Models\MenuItem::safeUrl($url),
                        'target' => ($item['target'] ?? '_self') === '_blank' ? '_blank' : '_self',
                    ];
                }

                return $result;
            }),
            new TwigFunction('action_label', static fn (string $action) => \App\Services\Security\Audit::label($action)),
            new TwigFunction('new_post_url', static fn (): string => new_post_url()),
            new TwigFunction('post_edit_url', static fn (?array $post = null): string => post_edit_url($post)),
            new TwigFunction('absolute_url', static fn (string $path = '/') => \App\Services\Http\Url::absolute($path)),
            new TwigFunction('route', static fn (string $name, array $params = [], string $method = 'get'): string => route($name, $params, $method)),
            new TwigFunction('plugin_route', static fn (string $name, array $params = [], string $method = 'get'): string => plugin_route($name, $params, $method)),
            new TwigFunction('content_route', static fn (string $name, array $params = [], string $method = 'get', ?string $locale = null): string => content_route($name, $params, $method, $locale)),
            new TwigFunction('content_url', static fn (string $path = '/', ?string $locale = null): string => \App\Services\Http\Url::content($path, $locale)),
            new TwigFunction('author_url', static fn (string $username, ?string $locale = null): string => \App\Services\Http\AuthorUrl::canonical($username, $locale)),
            new TwigFunction('term_url', static fn (string $taxonomy, ?string $slug, ?string $locale = null): string => \App\Services\Http\Url::term($taxonomy, (string) $slug, $locale)),
            new TwigFunction('content_locale', static fn (): string => ContentLocale::current()),
        new TwigFunction('seo_schema', static fn (?array $post = null, ?array $listing = null): string => \App\Services\Seo\StructuredData::json($post, $listing), ['is_safe' => ['html']]),
            new TwigFunction('current_url', static fn () => \App\Services\Http\Url::current()),
            new TwigFunction('canonical_url', static fn () => \App\Services\Http\Url::canonical()),
            new TwigFunction('captcha_enabled', static fn (string $form = 'register') => \App\Services\Security\Captcha::enabledFor($form)),
            new TwigFunction('captcha_widget', static fn (string $form = 'register') => \App\Services\Security\Captcha::widget($form), ['is_safe' => ['html']]),
            new TwigFunction('get_flash', static fn (string $key, $default = null) => BaseContainer::instance()->appSession()->getFlash($key, $default)),
            new TwigFunction('csrf_token', static fn (): string => \App\Services\Security\Csrf::token()),
            // Локализованная дата: date_locale(post.published_at, 'long').
            // Дизайн-токены темы из theme.json (акцент, цвета, радиус, шрифт).
            // Текущий путь запроса без query — для aria-current в меню.
            new TwigFunction('current_path', static function (): string {
                $path = parse_url(\App\Services\Http\Url::current(), PHP_URL_PATH);

                return is_string($path) && $path !== '' ? $path : '/';
            }),
            new TwigFunction('csp_nonce', static fn (): string => \App\Services\Security\Csp::nonce()),
            new TwigFunction('theme_css_version', static fn (): string => \App\Services\Themes\ThemeVars::version()),
            new TwigFunction('theme_tokens', static function (): array {
                $themes = BaseContainer::instance()->themes();

                return $themes->tokens($themes->active());
            }),
            // Возможности активной темы: шаблон не показывает то, что тема не умеет.
            new TwigFunction('theme_supports', static function (string $feature): bool {
                $themes = BaseContainer::instance()->themes();

                return $themes->supports($themes->active(), $feature);
            }),
            new TwigFunction('date_locale', static function (mixed $value, string $style = 'short_time', ?string $locale = null): string {
                return \App\Services\I18n\DateFormatter::format(
                    $value,
                    $style,
                    $locale ?? \App\Services\I18n\TranslatorService::instance()->locale()
                );
            }),
            new TwigFunction('date_relative', static function (mixed $value, bool $withTime = true, ?string $locale = null): string {
                $result = \App\Services\I18n\DateFormatter::relative(
                    $value,
                    $locale ?? \App\Services\I18n\TranslatorService::instance()->locale(),
                    $withTime
                );

                return $result['label'] ?? '';
            }),
            new TwigFunction('reactions_on', static function (): bool {
                try {
                    return \App\Services\Reactions\ReactionSettings::enabled('post')
                        || \App\Services\Reactions\ReactionSettings::enabled('comment');
                } catch (\Throwable) {
                    return false;
                }
            }),
            new TwigFunction('pending_comments_count', static function (): int {
                try {
                    return BaseContainer::instance()->comment()->countPending();
                } catch (\Throwable) {
                    return 0;
                }
            }),
            new TwigFunction('pending_questions_count', static function (): int {
                try {
                    return BaseContainer::instance()->entryAdminQuery()->countPendingQuestions();
                } catch (\Throwable) {
                    return 0;
                }
            }),
            new TwigFunction('pending_webmentions_count', static function (): int {
                try {
                    return BaseContainer::instance()->webmention()->countPending();
                } catch (\Throwable) {
                    return 0;
                }
            }),
            new TwigFunction('unread_contact_count', static function (): int {
                try {
                    return BaseContainer::instance()->contactMessage()->countUnread();
                } catch (\Throwable) {
                    return 0;
                }
            }),

            // Последние уведомления для выпадающего списка (колокольчик).
            new TwigFunction('latest_notifications', static function (int $limit = 5): array {
                static $cache = [];
                if (isset($cache[$limit])) {
                    return $cache[$limit];
                }

                try {
                    $userId = self::authService()->id();

                    return $cache[$limit] = $userId === null
                        ? []
                        : BaseContainer::instance()->notification()->latest($userId, $limit);
                } catch (\Throwable) {
                    return $cache[$limit] = [];
                }
            }),            // Непрочитанные уведомления текущего пользователя (колокольчик).
            new TwigFunction('unread_notifications_count', static function (): int {
                static $count = null;
                if ($count !== null) {
                    return $count;
                }

                try {
                    $userId = self::authService()->id();

                    return $count = $userId === null ? 0 : BaseContainer::instance()->notification()->unreadCount($userId);
                } catch (\Throwable) {
                    return $count = 0;
                }
            }),
            new TwigFunction('banned_users_count', static function (): int {
                try {
                    return BaseContainer::instance()->userQuery()->countBanned();
                } catch (\Throwable) {
                    return 0;
                }
            }),

            // Остался ли файл установщика (предупреждение в админке по безопасности).
            new TwigFunction('install_file_exists', static function (): bool {
                return is_file(dirname(__DIR__, 3) . '/public/install.php');
            }),

            // Точки расширения для плагинов прямо в шаблонах.
            new TwigFunction('do_action', static function (string $hook, mixed ...$args): string {
                ob_start();
                BaseContainer::instance()->hooks()->doAction($hook, ...$args);

                return (string) ob_get_clean();
            }, ['is_safe' => ['html']]),
            new TwigFunction(
                'apply_filters',
                static fn (string $hook, mixed $value, mixed ...$args) => BaseContainer::instance()->hooks()->applyFilters($hook, $value, ...$args)
            ),
        ];
    }
}
