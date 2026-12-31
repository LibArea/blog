<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Bootstrap\Services\RequestIdInterface;
use App\Contracts\Database;
use App\Contracts\Redirect as RedirectContract;
use App\Contracts\Request as RequestContract;
use App\Contracts\RuntimeConfig as RuntimeConfigContract;
use App\Contracts\Session as SessionContract;
use App\Contracts\UrlRouter;
use App\Models\AccessGrant;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\Media;
use App\Models\MenuItem;
use App\Models\Migration;
use App\Models\Notification;
use App\Models\OAuthIdentity;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\Entry;
use App\Models\EntryContent;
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
use App\Services\Access\SiteAccess;
use App\Services\Admin\Dashboard;
use App\Services\Admin\EntryAdminService;
use App\Services\Admin\LegalPages;
use App\Services\Admin\TypeFields;
use App\Services\Analytics\Analytics;
use App\Services\Analytics\EntryViews;
use App\Services\Content\AuthorEntries;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTypesService;
use App\Services\Content\EntryTranslations;
use App\Services\Feed\FeedQuery;
use App\Services\Security\Audit;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use App\Services\Security\SectionModerators;
use App\Services\Security\Throttle;
use App\Services\Themes\ThemeVars;
use App\Services\Admin\EntryFormService;
use App\Services\Admin\RevisionAdminService;
use App\Services\Admin\SettingsService;
use App\Services\Auth\AuthService;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Comments\CommentService;
use App\Services\Consent\Consent;
use App\Services\Content\ContentAudit;
use App\Services\Content\EntryCreator;
use App\Services\Content\EntryInput;
use App\Services\Content\EntryPersistence;
use App\Services\Content\EntrySaveEvents;
use App\Services\Content\EntryTaxonomies;
use App\Services\Content\EntryUpdater;
use App\Services\Content\EntryViewData;
use App\Services\Content\MediaUploadService;
use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\EntryLinkResolver;
use App\Services\EditorJsRenderer;
use App\Services\Content\EditorJsSanitizer;
use App\Services\Export\ContentExport;
use App\Services\Export\ContentImport;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Import\WordPressHtml;
use App\Services\Import\WordPressImporter;
use App\Services\Maintenance\Maintenance;
use App\Services\Hooks\HookManager;
use App\Services\Health\Readiness;
use App\Services\Notifications\Notify;
use App\Services\OAuth\OAuthService;
use App\Services\Payments\PaymentService;
use App\Services\Plugins\PluginManager;
use App\Services\Profile\ProfileFields;
use App\Services\Webmention\WebmentionFetcher;
use App\Services\Webmention\WebmentionOutgoingService;
use App\Services\Webmention\WebmentionService;
use App\Services\Seo\IndexNow;
use App\Services\Seo\ListingSeo;
use App\Services\Settings\TypedSettings;
use App\Services\System\Version;
use App\Services\Themes\ThemeManager;
use App\Services\Themes\ViewFinder;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Constructor\Containers\CoreContainer;

/**
 * The services defined in the container are available in classes inherited from `Hleb\Base\Container`.
 * Standard classes of the framework - controllers, mediators, commands, etc.
 * already have such an implementation.
 *
 * To naturally determine the contents of the container - its configuration is
 * this class and its `ContainerInterface` interface. To add your class or service
 * into the container, you must specify a match in the match operator, so that
 * when requested, only those data that corresponded to the request were created and returned.
 *
 * If the object being invoked is too complex to place the initialization in the match response,
 * then you can do the initialization separately, for example in a class
 * App\Bootstrap\Services\ServiceName and assign the latter as a singleton.
 *
 * In order for the IDE to generate adequate hints for the returned class, it is necessary
 * add a method in the current class with the return type of the interface of this class,
 * as already done for `requestId`.
 * After that, you need to define a new method in the `ContainerInterface` interface.
 * For example, to call in the controller $this->container->requestId() would be interfaced
 * is defined and the IDE will list the available actions.
 *
 *
 * Определённые в контейнере сервисы доступны в классах унаследованных от `Hleb\Base\Container`.
 * Стандартные классы фреймворка - контроллеры, посредники, команды и т.д.
 * уже имеют такую реализацию.
 *
 * Для естественного определения содержимого контейнера - его конфигурацию составляют
 * этот класс и его интерфейс `ContainerInterface`. Чтобы добавить свой класс или сервис
 * в контейнер, необходимо указать соответствие в операторе match, таким образом, чтобы
 * при запросе создавались и отдавались только те данные, которые соответствуют запросу.
 *
 * Если инициируемый объект слишком сложен, чтобы поместить инициализацию в ответ match,
 * то можно сделать инициализацию отдельно, например в классе
 * App\Bootstrap\Services\ServiceName и назначить последний как singleton.
 *
 * Чтобы IDE создавало адекватные подсказки по возвращаемому классу, необходимо
 * добавить в текущем классе метод с возвращаемым типом интерфейса этого класса,
 * как это уже сделано для `requestId`.
 * После этого нужно новый метод определить в интерфейсе `ContainerInterface`.
 * Например, для вызова в контроллере $this->container->requestId() будет
 * определён интерфейс и IDE выведет список доступных действий.
 */
#[Dependency]
final class BaseContainer extends CoreContainer implements ContainerInterface
{
    /**
     * Calling an initiated container by interface or class name.
     *
     * Вызов инициированного контейнера по интерфейсу или названию класса.
     */
    #[\Override]
    final public function get(string $id): mixed
    {
        // If a singleton is needed, then the object must be created in a `ContainerFactory`.
        // Если нужен singleton, то объект должен быть создан в `ContainerFactory`.
        return ContainerFactory::getSingleton($id) ?? match ($id) {
            // Here you can map the interface (or name) to the creation of the corresponding object.
            // Здесь можно сопоставить интерфейс (или название) с созданием соответствующего объекта.
            // ... //

            // Getting standard containers (singletons), with the ability to override them in ContainerFactory.
            // Получение стандартных контейнеров (singletons), с возможностью переопределить в ContainerFactory.
            default => parent::get($id),
        };
    }


    /*
     * Methods for a specific service each, after adding a method it will be available
     * like $this->container->{method}() in classes inherited from Hleb\Base\Container.
     *
     * Методы для конкретного сервиса каждый, после добавления метода он будет доступен
     * как $this->container->{method}() в классах унаследованных от Hleb\Base\Container.
     */

    /** @inheritDoc */
    #[\Override]
    final public function requestId(): RequestIdInterface
    {
        return $this->get(RequestIdInterface::class);
    }

    /** Сервис управления темами. */
    #[\Override]
    final public function themes(): ThemeManager
    {
        return $this->get(ThemeManager::class);
    }

    /** Рендер шаблонов тем через Twig. */
    #[\Override]
    final public function viewFinder(): ViewFinder
    {
        return $this->get(ViewFinder::class);
    }

    /** Менеджер хуков (Hook API). */
    #[\Override]
    final public function hooks(): HookManager
    {
        return $this->get(HookManager::class);
    }

    /** Менеджер плагинов. */
    #[\Override]
    final public function plugins(): PluginManager
    {
        return $this->get(PluginManager::class);
    }

    /** Типизированные настройки сайта. */
    final public function typedSettings(): TypedSettings
    {
        return $this->get(TypedSettings::class);
    }

    /** Запрос приложения без привязки к Hleb (контракт App\Contracts\Request). */
    final public function appRequest(): RequestContract
    {
        return $this->get(RequestContract::class);
    }

    final public function database(): Database
    {
        return $this->get(Database::class);
    }

    final public function appSession(): SessionContract
    {
        return $this->get(SessionContract::class);
    }

    final public function appRedirect(): RedirectContract
    {
        return $this->get(RedirectContract::class);
    }

    final public function runtimeConfig(): RuntimeConfigContract
    {
        return $this->get(RuntimeConfigContract::class);
    }

    final public function urlRouter(): UrlRouter
    {
        return $this->get(UrlRouter::class);
    }

    /** Сервис аутентификации: один экземпляр на запрос. */
    final public function auth(): AuthService
    {
        return $this->get(AuthService::class);
    }

    /** Реестр типов записей с настройками через конструктор. */
    final public function entryTypes(): EntryTypesService
    {
        return $this->get(EntryTypesService::class);
    }

    /** Аналитические сводки по записям (модель с внедрённым Database). */
    final public function entryStats(): EntryStats
    {
        return $this->get(EntryStats::class);
    }

    /** История прежних адресов записей (модель с внедрённым Database). */
    final public function entrySlug(): EntrySlug
    {
        return $this->get(EntrySlug::class);
    }

    /** Применённые миграции базы (модель с внедрённым Database). */
    final public function migration(): Migration
    {
        return $this->get(Migration::class);
    }

    /** Выборка страницы пользовательской ленты (модель с внедрённым Database). */
    final public function entryFeedQuery(): EntryFeedQuery
    {
        return $this->get(EntryFeedQuery::class);
    }

    /** Поиск по опубликованным записям (модель с внедрённым Database). */
    final public function entrySearch(): EntrySearch
    {
        return $this->get(EntrySearch::class);
    }

    /** Дневная статистика просмотров (модель с внедрённым Database). */
    final public function entryViewDaily(): EntryViewDaily
    {
        return $this->get(EntryViewDaily::class);
    }

    /** Архив, карта сайта и дата обновления публикаций (модель с внедрённым Database). */
    final public function entryArchive(): EntryArchive
    {
        return $this->get(EntryArchive::class);
    }

    /** Счётчик попыток на таблице rate_limits (модель с внедрённым Database). */
    final public function rateLimit(): RateLimit
    {
        return $this->get(RateLimit::class);
    }

    /** Журнал аудита действий в админке (модель с внедрённым Database). */
    final public function auditLog(): AuditLog
    {
        return $this->get(AuditLog::class);
    }

    /** Журнал событий платёжных шлюзов (модель с внедрённым Database). */
    final public function paymentEvent(): PaymentEvent
    {
        return $this->get(PaymentEvent::class);
    }

    /** Подписки на ветки комментариев, авторов, категории и теги (модель с внедрённым Database). */
    final public function subscription(): Subscription
    {
        return $this->get(Subscription::class);
    }

    /** Дополнительные поля профиля (модель с внедрённым Database). */
    final public function userMeta(): UserMeta
    {
        return $this->get(UserMeta::class);
    }

    /** Выданные доступы к платному контенту (модель с внедрённым Database). */
    final public function accessGrant(): AccessGrant
    {
        return $this->get(AccessGrant::class);
    }

    /** Автосохранения черновиков редакторов (модель с внедрённым Database). */
    final public function entryAutosave(): EntryAutosave
    {
        return $this->get(EntryAutosave::class);
    }

    /** История версий записей (модель с внедрённым Database). */
    final public function entryRevision(): EntryRevision
    {
        return $this->get(EntryRevision::class);
    }

    /** Модераторы разделов (модель с внедрённым Database). */
    final public function sectionModerator(): SectionModerator
    {
        return $this->get(SectionModerator::class);
    }

    /** Попытки оплаты у внешнего провайдера (модель с внедрённым Database). */
    final public function payment(): Payment
    {
        return $this->get(Payment::class);
    }

    /** Заказы (донат, покупка записи) (модель с внедрённым Database). */
    final public function paymentOrder(): PaymentOrder
    {
        return $this->get(PaymentOrder::class);
    }

    /** Метаданные записей (модель с внедрённым Database). */
    final public function entryMeta(): EntryMeta
    {
        return $this->get(EntryMeta::class);
    }

    /** Соавторы записей (модель с внедрённым Database). */
    final public function entryAuthor(): EntryAuthor
    {
        return $this->get(EntryAuthor::class);
    }

    /** Привязки внешних аккаунтов OAuth (модель с внедрённым Database). */
    final public function oauthIdentity(): OAuthIdentity
    {
        return $this->get(OAuthIdentity::class);
    }

    /** Сообщения обратной связи (модель с внедрённым Database). */
    final public function contactMessage(): ContactMessage
    {
        return $this->get(ContactMessage::class);
    }

    /** Уведомления на сайте (модель с внедрённым Database). */
    final public function notification(): Notification
    {
        return $this->get(Notification::class);
    }

    /** Реакции на посты и комментарии (модель с внедрённым Database). */
    final public function reaction(): Reaction
    {
        return $this->get(Reaction::class);
    }

    /** Пункты меню сайта (модель с внедрённым Database). */
    final public function menuItem(): MenuItem
    {
        return $this->get(MenuItem::class);
    }

    /** Webmention: входящие и очередь исходящих (модель с внедрённым Database). */
    final public function webmention(): Webmention
    {
        return $this->get(Webmention::class);
    }

    /** Медиафайлы (модель с внедрённым Database). */
    final public function media(): Media
    {
        return $this->get(Media::class);
    }

    /** Комментарии к постам (модель с внедрённым Database). */
    final public function comment(): Comment
    {
        return $this->get(Comment::class);
    }

    /** Чтения по пользователям: поиск, списки, счётчики, баны (модель с внедрённым Database). */
    final public function userQuery(): UserQuery
    {
        return $this->get(UserQuery::class);
    }

    /** Запись пользователя: роли, баны, пароль, 2FA (модель с внедрённым Database). */
    final public function user(): User
    {
        return $this->get(User::class);
    }

    /** Записи: создание, изменение, удаление, адреса и токены (модель с внедрённым Database). */
    final public function entry(): Entry
    {
        return $this->get(Entry::class);
    }

    /** Админские выборки записей (модель с внедрённым Database). */
    final public function entryAdminQuery(): EntryAdminQuery
    {
        return $this->get(EntryAdminQuery::class);
    }

    /** Публичные выборки записей: лента, страницы, поиск, архив, похожие (модель с внедрённым Database). */
    final public function entryQuery(): EntryQuery
    {
        return $this->get(EntryQuery::class);
    }

    /** Таксономии: категории и теги (модель с внедрённым Database). */
    final public function taxonomy(): Taxonomy
    {
        return $this->get(Taxonomy::class);
    }

    /** Синхронизация рубрик и тегов записи с внедрённой Taxonomy. */
    final public function entryTaxonomies(): EntryTaxonomies
    {
        return new EntryTaxonomies($this->taxonomy());
    }

    /** Общий конвейер сохранения записи с зависимостями через конструктор. */
    final public function entryPersistence(): EntryPersistence
    {
        return new EntryPersistence(
            $this->database(),
            $this->entry(),
            $this->entryAdminQuery(),
            $this->entryAuthor(),
            $this->entryRevision(),
            $this->entrySlug(),
            $this->entryTaxonomies(),
        );
    }

    /** События сохранения записи с зависимостями через конструктор. */
    final public function entrySaveEvents(): EntrySaveEvents
    {
        return new EntrySaveEvents(
            $this->hooks(),
            $this->entryAdminQuery(),
            $this->webmentionOutgoingService(),
        );
    }

    /** Создание записи через конвейер сохранения. */
    final public function entryCreator(): EntryCreator
    {
        return new EntryCreator($this->entryPersistence(), $this->entrySaveEvents(), $this->entryInput());
    }

    /** Обновление записи через конвейер сохранения. */
    final public function entryUpdater(): EntryUpdater
    {
        return new EntryUpdater($this->entryAdminQuery(), $this->entryPersistence(), $this->entrySaveEvents(), $this->entryInput());
    }

    /** Сценарии сохранения записей админки с зависимостями через конструктор. */
    final public function entryAdminService(EntryFormService $forms): EntryAdminService
    {
        return new EntryAdminService(
            $forms,
            $this->entryPersistence(),
            $this->database(),
            $this->entryAdminQuery(),
            $this->entry(),
            $this->taxonomy(),
            $this->entryAuthor(),
            $this->entryAutosave(),
            $this->entryRevision(),
        );
    }

    /** Разбор и проверка форм записей с зависимостями через конструктор. */
    final public function entryFormService(RequestContract $request, \Closure $translator): EntryFormService
    {
        return new EntryFormService(
            $request,
            $this->appSession(),
            $this->appRedirect(),
            $this->taxonomy(),
            $this->entry(),
            $this->entryAdminQuery(),
            $this->entryAutosave(),
            $this->menuItem(),
            $this->entryTaxonomies(),
            $this->editorJsSanitizer(),
            $translator,
        );
    }

    /** Аутентификация через внешних OAuth-провайдеров. */
    final public function oauthService(): OAuthService
    {
        return $this->get(OAuthService::class);
    }

    /** Платёжное ядро с зависимостями через конструктор. */
    final public function paymentService(): PaymentService
    {
        return new PaymentService(
            $this->database(),
            $this->entryQuery(),
            $this->entryAuthor(),
            $this->accessGrant(),
            $this->paymentOrder(),
            $this->payment(),
            $this->paymentEvent(),
        );
    }

    /** Уведомления на сайте с зависимостями через конструктор. */
    final public function notify(): Notify
    {
        return new Notify(
            $this->notification(),
            $this->comment(),
            $this->subscription(),
            $this->entryAuthor(),
            $this->entryAdminQuery(),
            $this->userQuery(),
            $this->user(),
            $this->entryMeta(),
            $this->gate(),
            $this->mailer(),
        );
    }

    /** Данные главной страницы админки с зависимостями через конструктор. */
    final public function dashboardService(?int $authorId = null): Dashboard
    {
        return new Dashboard(
            $authorId,
            $this->entryStats(),
            $this->entryViewDaily(),
            $this->entryAdminQuery(),
            $this->comment(),
            $this->media(),
            $this->contactMessage(),
            $this->webmention(),
            $this->userQuery(),
            $this->maintenanceService(),
            $this->readinessService(),
            $this->version(),
            $this->typedSettings(),
            $this->s3Storage(),
        );
    }

    /** История версий записи с зависимостями через конструктор. */
    final public function revisionAdminService(): RevisionAdminService
    {
        return new RevisionAdminService(
            $this->database(),
            $this->entryAdminQuery(),
            $this->entryRevision(),
            $this->entry(),
            $this->auditService(),
            $this->editorJsRenderer(),
            new \App\Services\RevisionDiff(),
        );
    }

    /** Исходящие Webmention с зависимостями через конструктор. */
    final public function webmentionOutgoingService(): WebmentionOutgoingService
    {
        return new WebmentionOutgoingService(
            $this->webmention(),
            $this->entryQuery(),
            new WebmentionFetcher(),
            $this->editorJsRenderer(),
            $this->typedSettings(),
        );
    }

    /** Входящие Webmention с зависимостями через конструктор. */
    final public function webmentionService(): WebmentionService
    {
        return new WebmentionService(
            $this->webmention(),
            $this->entryQuery(),
            $this->notify(),
            $this->throttle(),
            $this->typedSettings(),
        );
    }

    /** Действия с комментарием по правилам CommentPolicy. */
    final public function commentActionsService(CommentPolicy $policy): CommentActions
    {
        return new CommentActions($policy, $this->comment(), $this->hooks(), $this->auditService());
    }

    /**
     * Правила действий с комментарием для текущего зрителя.
     *
     * @param array<string, mixed>|null $viewer
     */
    final public function commentPolicy(?array $viewer): CommentPolicy
    {
        return new CommentPolicy($viewer, $this->user(), $this->entryAuthor(), $this->gate());
    }

    /** Отчёт по качеству контента с зависимостями через конструктор. */
    final public function contentAuditService(): ContentAudit
    {
        return new ContentAudit(
            $this->entryStats(),
            $this->taxonomy(),
            $this->entryQuery(),
            $this->entryContent(),
        );
    }

    /** Загрузка изображения в медиатеку с зависимостями через конструктор. */
    final public function mediaUploadService(): MediaUploadService
    {
        return new MediaUploadService($this->media(), new \App\Services\Images\ImageProcessor($this->typedSettings()));
    }

    /** Разбор ссылки на запись для редактора. */
    final public function entryLinkResolver(): EntryLinkResolver
    {
        return new EntryLinkResolver($this->entryQuery(), $this->hooks());
    }

    /** Рендер EditorJS с общими хуками плагинов. */
    final public function editorJsRenderer(): EditorJsRenderer
    {
        return new EditorJsRenderer($this->hooks());
    }

    /** Санитайзер EditorJS с общими хуками плагинов. */
    final public function editorJsSanitizer(): EditorJsSanitizer
    {
        return new EditorJsSanitizer($this->hooks());
    }

    /** Правила встраивания с общими хуками плагинов. */
    final public function embedResolver(): EmbedResolver
    {
        return new EmbedResolver($this->hooks());
    }

    /** Проверка готовности сайта с зависимостями через конструктор. */
    final public function readinessService(): Readiness
    {
        return new Readiness(
            $this->database(),
            $this->userQuery(),
            $this->webmention(),
            $this->typedSettings(),
        );
    }

    /** Сбор и проверка формы настроек с зависимостями через конструктор. */
    final public function settingsService(RequestContract $request, \Closure $translator): SettingsService
    {
        return new SettingsService(
            $request,
            $this->entryQuery(),
            $this->typedSettings(),
            $translator,
        );
    }

    /** Экспорт контента с зависимостями через конструктор. */
    final public function contentExportService(?string $root = null): ContentExport
    {
        return new ContentExport(
            $root ?? dirname(__DIR__, 2),
            $this->entry(),
            $this->taxonomy(),
            $this->comment(),
            $this->user(),
            $this->media(),
            $this->menuItem(),
            $this->entryMeta(),
            $this->entryAuthor(),
            $this->version(),
            $this->typedSettings(),
        );
    }

    /** Импорт архива контента с зависимостями через конструктор. */
    final public function contentImportService(?string $root = null): ContentImport
    {
        return new ContentImport(
            $root ?? dirname(__DIR__, 2),
            $this->database(),
            $this->userQuery(),
            $this->user(),
            $this->media(),
            $this->taxonomy(),
            $this->entry(),
            $this->entryMeta(),
            $this->entryAuthor(),
            $this->comment(),
            $this->menuItem(),
        );
    }

    /** Импорт WordPress WXR с зависимостями через конструктор. */
    final public function wordpressImporter(int $fallbackAuthorId): WordPressImporter
    {
        return new WordPressImporter(
            $fallbackAuthorId,
            $this->database(),
            $this->entry(),
            $this->comment(),
            $this->taxonomy(),
            $this->userQuery(),
            new WordPressHtml($this->editorJsSanitizer()),
        );
    }

    /** Приём и уведомления комментариев с зависимостями через конструктор. */
    final public function commentService(RequestContract $request, \Closure $translator): CommentService
    {
        return new CommentService(
            $request,
            $this->hooks(),
            $this->entryQuery(),
            $this->auth(),
            $this->user(),
            $this->comment(),
            $this->notify(),
            $this->userQuery(),
            $this->entryAccess(),
            $this->throttle(),
            $this->typedSettings(),
            $this->spamChecker(),
            $this->captcha(),
            $this->mailer(),
            $translator,
        );
    }

    /** Обслуживание сайта с зависимостями через конструктор. */
    final public function maintenanceService(): Maintenance
    {
        return new Maintenance(
            $this->notify(),
            $this->webmention(),
            $this->notification(),
            $this->contactMessage(),
            $this->rateLimit(),
            $this->auditLog(),
            $this->entryAutosave(),
            $this->webmentionOutgoingService(),
            $this->plugins(),
            $this->urlRouter(),
            $this->hooks(),
            $this,
            $this->typedSettings(),
        );
    }

    /** Доступ к записям с учётом видимости и пароля. */
    final public function entryAccess(): EntryAccess
    {
        return new EntryAccess(
            $this->appSession(),
            $this->accessGrant(),
            $this->entryAuthor(),
            $this->contentPolicy(),
        );
    }

    /** Режим доступа к публичному сайту. */
    final public function siteAccess(): SiteAccess
    {
        return new SiteAccess($this->appSession(), $this->typedSettings());
    }

    /** Проверка антиспама с настройками из контейнера. */
    final public function spamChecker(): \App\Services\Security\SpamChecker
    {
        return new \App\Services\Security\SpamChecker($this->typedSettings());
    }

    /** Капча с настройками из контейнера. */
    final public function captcha(): \App\Services\Security\Captcha
    {
        return new \App\Services\Security\Captcha($this->typedSettings());
    }

    /** Почтовый транспорт с настройками из контейнера. */
    final public function mailer(): \App\Services\Mail\Mailer
    {
        return new \App\Services\Mail\Mailer($this->typedSettings());
    }

    /** Внешнее S3-хранилище с настройками из контейнера. */
    final public function s3Storage(): \App\Services\Backup\S3Storage
    {
        return new \App\Services\Backup\S3Storage($this->typedSettings());
    }

    /** Письма аккаунта с внедрённым почтовым транспортом. */
    final public function accountMailer(): \App\Services\Auth\AccountMailer
    {
        return new \App\Services\Auth\AccountMailer($this->mailer());
    }

    /** Поля типов записей. */
    final public function typeFields(): TypeFields
    {
        return new TypeFields($this->entryMeta());
    }

    /** Страницы политики для GDPR/капчи. */
    final public function legalPages(): LegalPages
    {
        return new LegalPages($this->entryQuery(), $this->typedSettings(), $this->captcha());
    }

    /** Переводы записи для переключателя языков. */
    final public function entryTranslations(): EntryTranslations
    {
        return new EntryTranslations($this->entryQuery());
    }

    /** Выборка страницы ленты. */
    final public function feedQuery(): FeedQuery
    {
        return new FeedQuery($this->entryFeedQuery());
    }

    /** Инициализация и версия CSS-переменных темы. */
    final public function themeVars(): ThemeVars
    {
        return new ThemeVars($this->themes(), $this->typedSettings());
    }

    /** Учёт просмотров записи. */
    final public function entryViews(): EntryViews
    {
        return new EntryViews($this->entryViewDaily(), $this->entryQuery());
    }

    /** Выборка записей автора. */
    final public function authorEntries(): AuthorEntries
    {
        return new AuthorEntries($this->entryQuery(), $this->feedVisibility());
    }

    /** Назначения модераторов разделов. */
    final public function sectionModerators(): SectionModerators
    {
        return new SectionModerators($this->sectionModerator());
    }

    /** Дополнительные поля профиля. */
    final public function profileFields(): ProfileFields
    {
        return new ProfileFields($this->userMeta());
    }

    /** Проверка и нормализация полей записи. */
    final public function entryInput(): EntryInput
    {
        return new EntryInput(
            $this->editorJsSanitizer(),
            $this->entry(),
            $this->entryAdminQuery(),
            $this->media(),
            $this->taxonomy(),
        );
    }

    /** Вычисляемые представления записи: HTML, анонсы, сборка карточек. */
    final public function entryContent(): EntryContent
    {
        return new EntryContent(
            $this->editorJsRenderer(),
            $this->hooks(),
            $this->feedVisibility(),
            $this->taxonomy(),
            $this->comment(),
            $this->reaction(),
            $this->entryMeta(),
            $this->entryAuthor(),
            $this->userQuery(),
            $this->entryAccess(),
        );
    }

    /** Данные шаблона страницы записи. */
    final public function entryViewData(): EntryViewData
    {
        return new EntryViewData(
            $this->hooks(),
            $this->typedSettings(),
            $this->userQuery(),
            $this->user(),
            $this->editorJsRenderer(),
            $this->entryContent(),
            $this->comment(),
            $this->auth(),
            $this->subscription(),
            $this->reaction(),
            $this->entryMeta(),
            $this->entryAuthor(),
            $this->entryQuery(),
            $this->taxonomy(),
            $this->webmention(),
            $this->entryTranslations(),
            $this->gate(),
        );
    }

    /** Уведомления IndexNow о сохранении и удалении записей. */
    final public function indexNow(): IndexNow
    {
        return new IndexNow($this->entryAdminQuery());
    }

    /** Версия движка и применённые миграции. */
    final public function version(): Version
    {
        return new Version($this->migration());
    }

    /** Баннер согласия на cookies. */
    final public function consent(): Consent
    {
        return new Consent($this->legalPages(), $this->typedSettings(), $this->analytics());
    }

    /** Счётчики аналитики с настройками из контейнера. */
    final public function analytics(): Analytics
    {
        return new Analytics($this->typedSettings());
    }

    /** SEO-заголовки и описания страниц-списков. */
    final public function listingSeo(): ListingSeo
    {
        return new ListingSeo($this->hooks(), $this->typedSettings());
    }

    /** Условие видимости записей в лентах и списках. */
    final public function feedVisibility(): FeedVisibility
    {
        return $this->get(FeedVisibility::class);
    }

    /** Реестр лент главной страницы. */
    final public function feedRegistry(): FeedRegistry
    {
        return $this->get(FeedRegistry::class);
    }

    /** Проверка прав по ролям. */
    final public function gate(): Gate
    {
        return new Gate(
            $this->userQuery(),
            $this->user(),
            $this->sectionModerators(),
        );
    }

    /** Политика доступа к контенту. */
    final public function contentPolicy(): ContentPolicy
    {
        return new ContentPolicy(
            $this->gate(),
            $this->taxonomy(),
            $this->entryAuthor(),
            $this->sectionModerators(),
        );
    }

    /** Реестр ролей и назначений. */
    final public function roleRegistry(): RoleRegistry
    {
        return new RoleRegistry($this->userQuery(), $this->user());
    }

    /** Журнал действий администраторов. */
    final public function auditService(): Audit
    {
        return new Audit($this->auth(), $this->auditLog());
    }

    /** Счётчик попыток RateLimit. */
    final public function throttle(): Throttle
    {
        return new Throttle($this->rateLimit());
    }

    // ... //
}
