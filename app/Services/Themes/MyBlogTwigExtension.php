<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Contracts\RuntimeConfig;
use App\Contracts\Session;
use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\EntryAdminQuery;
use App\Models\EntryMeta;
use App\Models\EntryQuery;
use App\Models\MenuItem;
use App\Models\Notification;
use App\Models\Taxonomy;
use App\Models\UserQuery;
use App\Models\Webmention;
use App\Services\Admin\LegalPages;
use App\Services\Auth\AuthService;
use App\Services\Content\EntryTypes;
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\HookManager;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\LocaleFormatter;
use App\Services\I18n\Locales;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\PluginManager;
use App\Services\Security\ContentPolicy;
use App\Services\Settings\TypedSettings;
use App\Services\Consent\Consent;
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

    public function __construct(
        private readonly TypedSettings $settings,
        private readonly AuthService $auth,
        private readonly RuntimeConfig $runtimeConfig,
        private readonly ThemeManager $themes,
        private readonly Taxonomy $taxonomy,
        private readonly EntryQuery $entryQuery,
        private readonly Comment $comment,
        private readonly PluginManager $plugins,
        private readonly EntryMeta $entryMeta,
        private readonly UserQuery $userQuery,
        private readonly MenuItem $menuItem,
        private readonly HookManager $hooks,
        private readonly Session $session,
        private readonly EntryAdminQuery $entryAdminQuery,
        private readonly Webmention $webmention,
        private readonly ContactMessage $contactMessage,
        private readonly Notification $notification,
        private readonly ThemeVars $themeVars,
        private readonly LegalPages $legalPages,
        private readonly ContentPolicy $contentPolicy,
        private readonly FeedVisibility $feedVisibility,
        private readonly Consent $consent,
        private readonly \App\Services\Security\Captcha $captcha,
    ) {
    }

    public static function translator(): TranslatorService
    {
        return self::$translator ??= TranslatorService::instance();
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
            'auth' => $this->auth,
            'current_locale' => self::translator()->locale(),
            'content_locale' => $contentLocale,
            'content_locale_intl' => Locales::get($contentLocale)->intl(),
            'supported_locales' => self::translator()->supported(),
            'locale_options' => Locales::options(),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('highlight', [self::class, 'highlight'], ['is_safe' => ['html']]),
            new TwigFilter('json_script', [self::class, 'jsonScript'], ['is_safe' => ['html']]),
            // Локализованная дата в шаблонах: {{ post.published_at|date_locale('long') }}.
            new TwigFilter('date_locale', function (mixed $value, string $style = 'short_time', ?string $locale = null): string {
                return \App\Services\I18n\DateFormatter::format(
                    $value,
                    $style,
                    $locale ?? \App\Services\I18n\TranslatorService::instance()->locale()
                );
            }),
            new TwigFilter('format_number', function (mixed $value, int $decimals = 0, ?string $locale = null): string {
                return LocaleFormatter::number(
                    is_numeric($value) ? (float) $value : 0.0,
                    $decimals,
                    $locale ?? TranslatorService::instance()->locale()
                );
            }),
            new TwigFilter('format_currency', function (mixed $amountMinor, string $currency, ?string $locale = null): string {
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
            fn (string $word): bool => mb_strlen($word) >= 2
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
        $settings = $this->settings;

        return [
            new TwigFunction('setting', fn (string $key, mixed $default = null) => $settings->get($key, $default)),
            new TwigFunction('config', fn (string $key, mixed $default = null) => $this->runtimeConfig->main($key) ?? $default),
            new TwigFunction('app_name', fn (): string => app_name()),
            new TwigFunction('registration_enabled', fn () => $settings->bool('site.registration_enabled')),
            // Доступные провайдеры внешнего входа: id и переведённое название.
            new TwigFunction('oauth_providers', function (): array {
                $items = [];
                foreach (\App\Services\OAuth\OAuthRegistry::enabled() as $provider) {
                    $items[] = [
                        'id' => $provider->id(),
                        'label' => self::translator()->t($provider->label()),
                    ];
                }

                return $items;
            }),
            new TwigFunction('asset', fn (string $path) => '/assets/' . ltrim($path, '/')),
            // Право типа записи: шаблоны админки проверяют auth.can(type_capability('post')).
            new TwigFunction('privacy_page', fn (): ?array => $this->legalPages->privacyPage()),
            new TwigFunction('consent_needed', fn (): bool => $this->consent->needed()),
            new TwigFunction('role_label', fn (string $role): string => \App\Services\Security\RoleRegistry::label($role)),
            new TwigFunction('type_capability', fn (string $type): string => EntryTypes::capability($type)),
            new TwigFunction('can_create_type', function (string $type): bool {
                $auth = $this->auth;
                $userId = $auth->id();

                return $userId !== null && $this->contentPolicy->canCreateType($type, $userId, $auth->user());
            }),
            new TwigFunction('admin_types', fn (): array => EntryTypes::adminTypes()),
            // Статика активной темы: themes/{slug}/assets; при отсутствии файла —
            // из базовой темы, затем из общих public/assets.
            new TwigFunction('theme_asset', function (string $path): string {
                $path = ltrim($path, '/');
                $themes = $this->themes;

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
            new TwigFunction('categories_list', function (): array {
                static $cache = null;

                return $cache ??= $this->taxonomy->all(\App\Models\Taxonomy::CATEGORY);
            }),
            new TwigFunction('first_page', function (): ?array {
                static $cache = null;
                static $loaded = false;
                if (!$loaded) {
                    $loaded = true;
                    $cache = $this->entryQuery->firstPage();
                }

                return $cache;
            }),
            new TwigFunction('archive_months', function (): array {
                static $cache = null;

                return $cache ??= $this->entryQuery->archiveMonths(
                    $this->feedVisibility->condition(
                        $this->feedVisibility->viewer(),
                        FeedVisibility::SCOPE_ARCHIVE
                    )
                );
            }),
            new TwigFunction('latest_comments', function (int $limit = 10): array {
                static $cache = null;

                return $cache ??= $this->comment->latestApproved($limit);
            }),
            // Статика плагина: plugin_asset('frontend-posts', 'js/modules/app.js')
            // поддерживает вложенные подпапки внутри assets и добавляет ?v=filemtime.
            new TwigFunction('plugin_asset', function (string $slug, string $file): string {
                $manifest = $this->plugins->manifest($slug);

                return \App\Services\Plugins\PluginAssets::url($slug, $file, $manifest);
            }),
            // Пункты меню административной панели из манифестов активных плагинов.
            // Показываем только те, на которые у роли есть право.
            new TwigFunction('plugin_admin_menu', function (): array {
                $path = parse_url(\App\Services\Http\Url::current(), PHP_URL_PATH);
                $auth = $this->auth;
                $menu = $this->plugins->adminMenu(is_string($path) ? $path : '/');

                return array_values(array_filter(
                    $menu,
                    fn (array $item): bool => $auth->can($item['capability'])
                ));
            }),
            // Метаданные записи из таблицы post_meta: post_meta(post.id, 'key', default).
            new TwigFunction('post_meta', function (int $postId, string $key, mixed $default = null): mixed {
                if ($postId < 1) {
                    return $default;
                }

                return $this->entryMeta->get($postId, $key, $default);
            }),
            new TwigFunction('asset_version', function (string $path): int {
                $file = dirname(__DIR__, 3) . '/public/assets/' . ltrim($path, '/');
                return is_file($file) ? (int) filemtime($file) : 0;
            }),
            new TwigFunction('image_path', fn (string $path, int $width = 1600) => \App\Services\Images\ImageProcessor::variantPath($path, $width)),
            new TwigFunction('image_srcset', fn (string $path) => \App\Services\Images\ImageProcessor::srcset($path)),
            new TwigFunction('image_size', fn (string $path, int $width = 1600) => \App\Services\Images\ImageProcessor::variantSize($path, $width)),
            new TwigFunction('owner_avatar', function (): ?string {
                static $loaded = false;
                static $path = null;
                if (!$loaded) {
                    $loaded = true;
                    $path = $this->userQuery->ownerAvatarPath();
                }

                return $path;
            }),
            new TwigFunction('auth', fn (): AuthService => $this->auth),
            new TwigFunction('__', fn (string $key, array $params = []) => self::translator()->t($key, $params)),
            new TwigFunction('n', fn (string $key, int $count, array $params = []) => self::translator()->n($key, $count, $params)),
            new TwigFunction('t', fn (string $key, array $params = []) => self::translator()->t($key, $params)),
            new TwigFunction('menu_items', function (): array {
                static $raw = null;
                if ($raw === null) {
                    try {
                        $raw = array_map(fn (array $row): array => [
                            'label' => (string) $row['label'],
                            'url' => \App\Models\MenuItem::safeUrl((string) $row['url']),
                            'target' => (string) ($row['target'] ?? '_self'),
                        ], $this->menuItem->visible());
                    } catch (\Throwable) {
                        $raw = [];
                    }
                }

                $items = $this->hooks->applyFilters(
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
            new TwigFunction('action_label', fn (string $action) => \App\Services\Security\Audit::label($action)),
            new TwigFunction('new_post_url', fn (): string => new_post_url()),
            new TwigFunction('post_edit_url', fn (?array $post = null): string => post_edit_url($post)),
            new TwigFunction('absolute_url', fn (string $path = '/') => \App\Services\Http\Url::absolute($path)),
            new TwigFunction('route', fn (string $name, array $params = [], string $method = 'get'): string => route($name, $params, $method)),
            new TwigFunction('plugin_route', fn (string $name, array $params = [], string $method = 'get'): string => plugin_route($name, $params, $method)),
            new TwigFunction('content_route', fn (string $name, array $params = [], string $method = 'get', ?string $locale = null): string => content_route($name, $params, $method, $locale)),
            new TwigFunction('content_url', fn (string $path = '/', ?string $locale = null): string => \App\Services\Http\Url::content($path, $locale)),
            new TwigFunction('author_url', fn (string $username, ?string $locale = null): string => \App\Services\Http\AuthorUrl::canonical($username, $locale)),
            new TwigFunction('term_url', fn (string $taxonomy, ?string $slug, ?string $locale = null): string => \App\Services\Http\Url::term($taxonomy, (string) $slug, $locale)),
            new TwigFunction('content_locale', fn (): string => ContentLocale::current()),
        new TwigFunction('seo_schema', fn (?array $post = null, ?array $listing = null): string => \App\Services\Seo\StructuredData::json($post, $listing), ['is_safe' => ['html']]),
            new TwigFunction('current_url', fn () => \App\Services\Http\Url::current()),
            new TwigFunction('canonical_url', fn () => \App\Services\Http\Url::canonical()),
            new TwigFunction('captcha_enabled', fn (string $form = 'register') => $this->captcha->enabledFor($form)),
            new TwigFunction('captcha_widget', fn (string $form = 'register') => $this->captcha->widget($form), ['is_safe' => ['html']]),
            new TwigFunction('get_flash', fn (string $key, $default = null) => $this->session->getFlash($key, $default)),
            new TwigFunction('csrf_token', fn (): string => \App\Services\Security\Csrf::token()),
            // Локализованная дата: date_locale(post.published_at, 'long').
            // Дизайн-токены темы из theme.json (акцент, цвета, радиус, шрифт).
            // Текущий путь запроса без query — для aria-current в меню.
            new TwigFunction('current_path', function (): string {
                $path = parse_url(\App\Services\Http\Url::current(), PHP_URL_PATH);

                return is_string($path) && $path !== '' ? $path : '/';
            }),
            new TwigFunction('csp_nonce', fn (): string => \App\Services\Security\Csp::nonce()),
            new TwigFunction('theme_css_version', fn (): string => $this->themeVars->version()),
            new TwigFunction('theme_tokens', function (): array {
                $themes = $this->themes;

                return $themes->tokens($themes->active());
            }),
            // Возможности активной темы: шаблон не показывает то, что тема не умеет.
            new TwigFunction('theme_supports', function (string $feature): bool {
                $themes = $this->themes;

                return $themes->supports($themes->active(), $feature);
            }),
            new TwigFunction('date_locale', function (mixed $value, string $style = 'short_time', ?string $locale = null): string {
                return \App\Services\I18n\DateFormatter::format(
                    $value,
                    $style,
                    $locale ?? \App\Services\I18n\TranslatorService::instance()->locale()
                );
            }),
            new TwigFunction('date_relative', function (mixed $value, bool $withTime = true, ?string $locale = null): string {
                $result = \App\Services\I18n\DateFormatter::relative(
                    $value,
                    $locale ?? \App\Services\I18n\TranslatorService::instance()->locale(),
                    $withTime
                );

                return $result['label'] ?? '';
            }),
            new TwigFunction('reactions_on', function (): bool {
                try {
                    return \App\Services\Reactions\ReactionSettings::enabled('post')
                        || \App\Services\Reactions\ReactionSettings::enabled('comment');
                } catch (\Throwable) {
                    return false;
                }
            }),
            new TwigFunction('pending_comments_count', function (): int {
                try {
                    return $this->comment->countPending();
                } catch (\Throwable) {
                    return 0;
                }
            }),
            new TwigFunction('pending_questions_count', function (): int {
                try {
                    return $this->entryAdminQuery->countPendingQuestions();
                } catch (\Throwable) {
                    return 0;
                }
            }),
            new TwigFunction('pending_webmentions_count', function (): int {
                try {
                    return $this->webmention->countPending();
                } catch (\Throwable) {
                    return 0;
                }
            }),
            new TwigFunction('unread_contact_count', function (): int {
                try {
                    return $this->contactMessage->countUnread();
                } catch (\Throwable) {
                    return 0;
                }
            }),

            // Последние уведомления для выпадающего списка (колокольчик).
            new TwigFunction('latest_notifications', function (int $limit = 5): array {
                static $cache = [];
                if (isset($cache[$limit])) {
                    return $cache[$limit];
                }

                try {
                    $userId = $this->auth->id();

                    return $cache[$limit] = $userId === null
                        ? []
                        : $this->notification->latest($userId, $limit);
                } catch (\Throwable) {
                    return $cache[$limit] = [];
                }
            }),            // Непрочитанные уведомления текущего пользователя (колокольчик).
            new TwigFunction('unread_notifications_count', function (): int {
                static $count = null;
                if ($count !== null) {
                    return $count;
                }

                try {
                    $userId = $this->auth->id();

                    return $count = $userId === null ? 0 : $this->notification->unreadCount($userId);
                } catch (\Throwable) {
                    return $count = 0;
                }
            }),
            new TwigFunction('banned_users_count', function (): int {
                try {
                    return $this->userQuery->countBanned();
                } catch (\Throwable) {
                    return 0;
                }
            }),

            // Остался ли файл установщика (предупреждение в админке по безопасности).
            new TwigFunction('install_file_exists', function (): bool {
                return is_file(dirname(__DIR__, 3) . '/public/install.php');
            }),

            // Точки расширения для плагинов прямо в шаблонах.
            new TwigFunction('do_action', function (string $hook, mixed ...$args): string {
                ob_start();
                $this->hooks->doAction($hook, ...$args);

                return (string) ob_get_clean();
            }, ['is_safe' => ['html']]),
            new TwigFunction(
                'apply_filters',
                fn (string $hook, mixed $value, mixed ...$args) => $this->hooks->applyFilters($hook, $value, ...$args)
            ),
        ];
    }
}
