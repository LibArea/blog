<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Bootstrap\Services\RequestIdService;
use App\Bootstrap\Services\RequestIdInterface;
use App\Contracts\Database;
use App\Contracts\MigrationRunner;
use App\Contracts\Redirect;
use App\Contracts\Request;
use App\Contracts\RuntimeConfig;
use App\Contracts\Session;
use App\Contracts\SettingsRepository;
use App\Contracts\UrlRouter;
use App\Models\AccessGrant;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\Db;
use App\Models\HlebConfigAdapter;
use App\Models\HlebMigrationAdapter;
use App\Models\HlebRedirectAdapter;
use App\Models\HlebRequestAdapter;
use App\Models\HlebSessionAdapter;
use App\Models\HlebUrlRouterAdapter;
use App\Models\Media;
use App\Models\MenuItem;
use App\Models\Migration;
use App\Models\Notification;
use App\Models\OAuthIdentity;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Entry;
use App\Models\PaymentOrder;
use App\Models\EntryAdminQuery;
use App\Models\EntryArchive;
use App\Models\EntryAuthor;
use App\Models\EntryAutosave;
use App\Models\EntryFeedQuery;
use App\Models\EntryMeta;
use App\Models\EntryQuery;
use App\Models\EntryRevision;
use App\Models\EntrySearch;
use App\Models\EntrySlug;
use App\Models\EntryStats;
use App\Models\EntryViewDaily;
use App\Models\RateLimit;
use App\Models\Reaction;
use App\Models\SectionModerator;
use App\Models\Subscription;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserMeta;
use App\Models\UserQuery;
use App\Models\Webmention;
use App\Repositories\DbSettingsRepository;
use App\Repositories\RuntimeDatabaseAdapter;
use App\Repositories\RuntimeSessionAdapter;
use App\Services\Access\SiteAccess;
use App\Services\Admin\LegalPages;
use App\Services\Analytics\Analytics;
use App\Services\Consent\Consent;
use App\Services\Auth\AuthService;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Feed\LatestFeed;
use App\Services\Hooks\HookManager;
use App\Services\I18n\TranslatorService;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use App\Services\OAuth\OAuthService;
use App\Services\Plugins\PluginManager;
use App\Services\Settings\SettingsSchema;
use App\Services\Settings\TypedSettings;
use App\Services\Themes\MyBlogTwigExtension;
use App\Services\Themes\ThemeManager;
use App\Services\Themes\ThemeVars;
use App\Services\Themes\ViewFinder;
use Hleb\Base\RollbackInterface;
use Hleb\Base\ResetInterface;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Constructor\Containers\BaseContainerFactory;
use Hleb\Reference\DbReference;
use Hleb\Reference\RequestReference;

#[Dependency]
final class ContainerFactory extends BaseContainerFactory
{
    /**
     * Getting the same class object (singleton).
     *
     * Получение одного и того же объекта класса (singleton).
     */
    public static function getSingleton(string $id): mixed
    {
        // Here objects are created as singletons according to the interface (or class) they correspond to.
        // Здесь создаются объекты как singleton согласно соответствию с интерфейсом (или классом).
        // Модели с внедрённым Database создаются заново на каждый вызов с текущим
        // адаптером (Db::adapter()), чтобы подмена Db::setAdapter() в тестах
        // действовала и не кэшировалась между тестами.
        $model = self::model($id);
        if ($model !== null) {
            return $model;
        }

        self::has($id) or self::$singletons[$id] = match ($id) {

            // An example of a custom service for getting a request ID.
            // Пример пользовательского сервиса для получения идентификатора запроса.
            RequestIdInterface::class => new RequestIdService(),

            // Один экземпляр HookManager на запрос: плагины и приложение используют его совместно.
            HookManager::class => new HookManager(),
            Gate::class => new Gate(
                self::getSingleton(UserQuery::class),
                self::getSingleton(User::class),
                new SectionModerators(self::getSingleton(SectionModerator::class)),
            ),
            ContentPolicy::class => new ContentPolicy(
                self::getSingleton(Gate::class),
                self::getSingleton(Taxonomy::class),
                self::getSingleton(EntryAuthor::class),
                new SectionModerators(self::getSingleton(SectionModerator::class)),
            ),
            // Менеджер плагинов (зависит от того же HookManager).
            PluginManager::class => new PluginManager(
                self::getSingleton(HookManager::class),
                self::getSingleton(TypedSettings::class),
            ),

            // Единый переводчик подменяет legacy static-локатор настроек.
            TranslatorService::class => new TranslatorService(
                self::getSingleton(TypedSettings::class),
            ),

            // ThemeManager — один экземпляр, ViewFinder получает его же (без дубля).
            ThemeManager::class => new ThemeManager(self::getSingleton(TypedSettings::class)),
            MyBlogTwigExtension::class => new MyBlogTwigExtension(
                self::getSingleton(TypedSettings::class),
                self::getSingleton(AuthService::class),
                self::getSingleton(RuntimeConfig::class),
                self::getSingleton(ThemeManager::class),
                self::getSingleton(Taxonomy::class),
                self::getSingleton(EntryQuery::class),
                self::getSingleton(Comment::class),
                self::getSingleton(PluginManager::class),
                self::getSingleton(EntryMeta::class),
                self::getSingleton(UserQuery::class),
                self::getSingleton(MenuItem::class),
                self::getSingleton(HookManager::class),
                self::getSingleton(Session::class),
                self::getSingleton(EntryAdminQuery::class),
                self::getSingleton(Webmention::class),
                self::getSingleton(ContactMessage::class),
                self::getSingleton(Notification::class),
                new ThemeVars(
                    self::getSingleton(ThemeManager::class),
                    self::getSingleton(TypedSettings::class),
                ),
                new LegalPages(
                    self::getSingleton(EntryQuery::class),
                    self::getSingleton(TypedSettings::class),
                    new \App\Services\Security\Captcha(self::getSingleton(TypedSettings::class)),
                ),
                self::getSingleton(ContentPolicy::class),
                self::getSingleton(FeedVisibility::class),
                new Consent(
                    new LegalPages(
                        self::getSingleton(EntryQuery::class),
                        self::getSingleton(TypedSettings::class),
                        new \App\Services\Security\Captcha(self::getSingleton(TypedSettings::class)),
                    ),
                    self::getSingleton(TypedSettings::class),
                    new Analytics(self::getSingleton(TypedSettings::class)),
                ),
                new \App\Services\Security\Captcha(self::getSingleton(TypedSettings::class)),
            ),
            ViewFinder::class => new ViewFinder(
                self::getSingleton(ThemeManager::class),
                self::getSingleton(PluginManager::class),
                self::getSingleton(MyBlogTwigExtension::class),
            ),

            // Настройки: типизированный сервис поверх контракта хранилища.
            SettingsSchema::class => new SettingsSchema(),
            SettingsRepository::class => new DbSettingsRepository(new RuntimeDatabaseAdapter()),
            TypedSettings::class => new TypedSettings(
                self::getSingleton(SettingsRepository::class),
                self::getSingleton(SettingsSchema::class),
            ),
            \App\Services\Security\Captcha::class => new \App\Services\Security\Captcha(
                self::getSingleton(TypedSettings::class),
            ),
            Analytics::class => new Analytics(
                self::getSingleton(TypedSettings::class),
            ),
            SiteAccess::class => new SiteAccess(
                self::getSingleton(Session::class),
                self::getSingleton(TypedSettings::class),
            ),
            \App\Services\Mail\Mailer::class => new \App\Services\Mail\Mailer(
                self::getSingleton(TypedSettings::class),
            ),
            \App\Services\Backup\S3Storage::class => new \App\Services\Backup\S3Storage(
                self::getSingleton(TypedSettings::class),
            ),
            \App\Services\Content\EntryTypesService::class => new \App\Services\Content\EntryTypesService(
                self::getSingleton(TypedSettings::class),
            ),

            // Контракты-обёртки над Hleb: те же адаптеры, что и за статическими фасадами.
            // Доступны из контейнера и для внедрения через конструктор.
            // Тот же адаптер, что и у фасада Db, — точки подмены в тестах продолжают работать.
            Database::class => new RuntimeDatabaseAdapter(),
            Session::class => new RuntimeSessionAdapter(),
            Redirect::class => new HlebRedirectAdapter(),
            RuntimeConfig::class => new HlebConfigAdapter(),
            UrlRouter::class => new HlebUrlRouterAdapter(),
            MigrationRunner::class => new HlebMigrationAdapter(),
            // Запрос приложения: обёртка текущего Hleb-запроса (один на запрос).
            Request::class => new HlebRequestAdapter(new RequestReference()),
            // Сервис аутентификации: один экземпляр на запрос (внутри кэш пользователя).
            FeedVisibility::class => new FeedVisibility(
                self::getSingleton(AuthService::class),
                self::getSingleton(HookManager::class),
                self::getSingleton(ContentPolicy::class),
            ),
            FeedRegistry::class => new FeedRegistry(
                new LatestFeed(
                    self::getSingleton(EntryQuery::class),
                    self::getSingleton(FeedVisibility::class),
                ),
            ),
            AuthService::class => new AuthService(
                self::getSingleton(Session::class),
                self::getSingleton(UserQuery::class),
                self::getSingleton(User::class),
                self::getSingleton(HookManager::class),
                self::getSingleton(Gate::class),
                self::getSingleton(TypedSettings::class),
            ),
            // OAuth: вход через внешних провайдеров и привязка аккаунтов.
            OAuthService::class => new OAuthService(
                self::getSingleton(Session::class),
                self::getSingleton(UserQuery::class),
                self::getSingleton(User::class),
                self::getSingleton(OAuthIdentity::class),
                self::getSingleton(Database::class),
                self::getSingleton(HookManager::class),
                self::getSingleton(AuthService::class),
                self::getSingleton(TypedSettings::class),
                new \App\Services\Mail\Mailer(self::getSingleton(TypedSettings::class)),
            ),
            // ... //

            default => null
        };

        return self::$singletons[$id];
    }

    /**
     * Модели с Database через конструктор (DI-миграция).
     * Создаются на каждый вызов с актуальным Db::adapter(), не кэшируются.
     */
    private static function model(string $id): ?object
    {
        return match ($id) {
            EntryStats::class => new EntryStats(Db::adapter()),
            EntrySlug::class => new EntrySlug(Db::adapter()),
            Migration::class => new Migration(Db::adapter()),
            EntryFeedQuery::class => new EntryFeedQuery(Db::adapter()),
            EntrySearch::class => new EntrySearch(Db::adapter()),
            EntryViewDaily::class => new EntryViewDaily(Db::adapter()),
            EntryArchive::class => new EntryArchive(Db::adapter()),
            RateLimit::class => new RateLimit(Db::adapter()),
            AuditLog::class => new AuditLog(Db::adapter()),
            PaymentEvent::class => new PaymentEvent(Db::adapter()),
            Subscription::class => new Subscription(Db::adapter()),
            UserMeta::class => new UserMeta(Db::adapter()),
            AccessGrant::class => new AccessGrant(Db::adapter()),
            EntryAutosave::class => new EntryAutosave(Db::adapter()),
            EntryRevision::class => new EntryRevision(Db::adapter()),
            SectionModerator::class => new SectionModerator(Db::adapter()),
            Payment::class => new Payment(Db::adapter()),
            PaymentOrder::class => new PaymentOrder(Db::adapter()),
            EntryMeta::class => new EntryMeta(Db::adapter()),
            EntryAuthor::class => new EntryAuthor(Db::adapter()),
            OAuthIdentity::class => new OAuthIdentity(Db::adapter()),
            ContactMessage::class => new ContactMessage(Db::adapter()),
            Notification::class => new Notification(Db::adapter()),
            Reaction::class => new Reaction(Db::adapter()),
            MenuItem::class => new MenuItem(Db::adapter()),
            Webmention::class => new Webmention(Db::adapter()),
            Media::class => new Media(Db::adapter()),
            Comment::class => new Comment(Db::adapter(), new Reaction(Db::adapter())),
            UserQuery::class => new UserQuery(Db::adapter()),
            User::class => new User(Db::adapter()),
            Entry::class => new Entry(Db::adapter()),
            EntryAdminQuery::class => new EntryAdminQuery(Db::adapter()),
            EntryQuery::class => new EntryQuery(Db::adapter()),
            Taxonomy::class => new Taxonomy(Db::adapter()),
            default => null,
        };
    }

    /**
     * A system method that resets class data on an asynchronous request.
     * This method is called by the framework once upon completion of each asynchronous request.
     * What is specified for asynchronous mode is equivalent to long-running mode.
     * If some data should not change during an asynchronous request, then you can exclude them.
     * For example:
     *
     * Системный метод, при помощи которого сбрасываются данные класса при асинхронном запросе.
     * Этот метод вызывается фреймворком при завершении каждого асинхронного запроса один раз.
     * То, что указано для асинхронного равнозначно и для long-running режима.
     * Если какие-то данные не должны меняться при асинхронном запросе, то можно их исключить.
     * Например:
     *
     *  ```php
     *
     * foreach(self::$singletons as $key => $value) {
     *    if ($key === DbInterface::class) continue;
     *    unset(self::$singletons[$key], self::$customServiceKeys[$key]);
     * }
     * ```
     * @see RollbackInterface - the recommended way to reload class state during an asynchronous request.
     *                        - рекомендуемый способ перезагрузки состояния класса при асинхронном запросе.
     *
     * @see ResetInterface - the recommended way to reset the state of container objects during an asynchronous request.
     *                     - рекомендуемый способ сброса состояния объектов контейнера при асинхронном запросе.
     *
     * @inheritDoc
     */
    #[\Override]
    public static function rollback(): void
    {
        self::$singletons = [];
        self::$customServiceKeys = null;

        // The connection to the database is reset with each asynchronous request.
        // Сбрасывается подключение к БД при каждом асинхронном запросе.
        DbReference::rollback();
    }
}
