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
use App\Services\Analytics\EntryViews;
use App\Services\Content\AuthorEntries;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTypesService;
use App\Services\Content\EntryTranslations;
use App\Services\Content\EntryViewData;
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
use App\Services\Content\MediaUploadService;
use App\Services\Content\EditorJsSanitizer;
use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\EntryLinkResolver;
use App\Services\EditorJsRenderer;
use App\Services\Export\ContentExport;
use App\Services\Export\ContentImport;
use App\Services\Feed\FeedRegistry;
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\HookManager;
use App\Services\Health\Readiness;
use App\Services\Import\WordPressImporter;
use App\Services\Maintenance\Maintenance;
use App\Services\Notifications\Notify;
use App\Services\OAuth\OAuthService;
use App\Services\Payments\PaymentService;
use App\Services\Plugins\PluginManager;
use App\Services\Seo\IndexNow;
use App\Services\Seo\ListingSeo;
use App\Services\Profile\ProfileFields;
use App\Services\Settings\TypedSettings;
use App\Services\System\Version;
use App\Services\Themes\ThemeManager;
use App\Services\Themes\ViewFinder;
use App\Services\Webmention\WebmentionOutgoingService;
use App\Services\Webmention\WebmentionService;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Constructor\Containers\CoreContainerInterface;

#[Dependency]
interface ContainerInterface extends CoreContainerInterface
{
    /**
     * An example of a method for a container that returns a request ID.
     *
     * Пример метода для контейнера, который возвращает идентификатор запроса.
     */
    public function requestId(): RequestIdInterface;

    /** Сервис управления темами. */
    public function themes(): ThemeManager;

    /** Рендер шаблонов тем через Twig. */
    public function viewFinder(): ViewFinder;

    /** Менеджер хуков (Hook API). */
    public function hooks(): HookManager;

    /** Менеджер плагинов. */
    public function plugins(): PluginManager;

    /** Типизированные настройки сайта. */
    public function typedSettings(): TypedSettings;

    /** Запрос приложения без привязки к Hleb (контракт App\Contracts\Request). */
    public function appRequest(): RequestContract;

    /** Доступ к БД через контракт Database. */
    public function database(): Database;

    /** Сессия через контракт Session. */
    public function appSession(): SessionContract;

    /** HTTP-редирект через контракт Redirect. */
    public function appRedirect(): RedirectContract;

    /** Конфигурация выполнения через контракт RuntimeConfig. */
    public function runtimeConfig(): RuntimeConfigContract;

    /** Генератор адресов по маршрутам без привязки к Hleb. */
    public function urlRouter(): UrlRouter;

    /** Сервис аутентификации: один экземпляр на запрос. */
    public function auth(): AuthService;

    /** Реестр типов записей с настройками через конструктор. */
    public function entryTypes(): EntryTypesService;

    /** Аналитические сводки по записям (модель с внедрённым Database). */
    public function entryStats(): EntryStats;

    /** История прежних адресов записей (модель с внедрённым Database). */
    public function entrySlug(): EntrySlug;

    /** Применённые миграции базы (модель с внедрённым Database). */
    public function migration(): Migration;

    /** Выборка страницы пользовательской ленты (модель с внедрённым Database). */
    public function entryFeedQuery(): EntryFeedQuery;

    /** Поиск по опубликованным записям (модель с внедрённым Database). */
    public function entrySearch(): EntrySearch;

    /** Дневная статистика просмотров (модель с внедрённым Database). */
    public function entryViewDaily(): EntryViewDaily;

    /** Архив, карта сайта и дата обновления публикаций (модель с внедрённым Database). */
    public function entryArchive(): EntryArchive;

    /** Счётчик попыток на таблице rate_limits (модель с внедрённым Database). */
    public function rateLimit(): RateLimit;

    /** Журнал аудита действий в админке (модель с внедрённым Database). */
    public function auditLog(): AuditLog;

    /** Журнал событий платёжных шлюзов (модель с внедрённым Database). */
    public function paymentEvent(): PaymentEvent;

    /** Подписки на ветки комментариев, авторов, категории и теги (модель с внедрённым Database). */
    public function subscription(): Subscription;

    /** Дополнительные поля профиля (модель с внедрённым Database). */
    public function userMeta(): UserMeta;

    /** Выданные доступы к платному контенту (модель с внедрённым Database). */
    public function accessGrant(): AccessGrant;

    /** Автосохранения черновиков редакторов (модель с внедрённым Database). */
    public function entryAutosave(): EntryAutosave;

    /** История версий записей (модель с внедрённым Database). */
    public function entryRevision(): EntryRevision;

    /** Модераторы разделов (модель с внедрённым Database). */
    public function sectionModerator(): SectionModerator;

    /** Попытки оплаты у внешнего провайдера (модель с внедрённым Database). */
    public function payment(): Payment;

    /** Заказы (донат, покупка записи) (модель с внедрённым Database). */
    public function paymentOrder(): PaymentOrder;

    /** Метаданные записей (модель с внедрённым Database). */
    public function entryMeta(): EntryMeta;

    /** Соавторы записей (модель с внедрённым Database). */
    public function entryAuthor(): EntryAuthor;

    /** Привязки внешних аккаунтов OAuth (модель с внедрённым Database). */
    public function oauthIdentity(): OAuthIdentity;

    /** Сообщения обратной связи (модель с внедрённым Database). */
    public function contactMessage(): ContactMessage;

    /** Уведомления на сайте (модель с внедрённым Database). */
    public function notification(): Notification;

    /** Реакции на посты и комментарии (модель с внедрённым Database). */
    public function reaction(): Reaction;

    /** Пункты меню сайта (модель с внедрённым Database). */
    public function menuItem(): MenuItem;

    /** Webmention: входящие и очередь исходящих (модель с внедрённым Database). */
    public function webmention(): Webmention;

    /** Медиафайлы (модель с внедрённым Database). */
    public function media(): Media;

    /** Комментарии к постам (модель с внедрённым Database). */
    public function comment(): Comment;

    /** Чтения по пользователям: поиск, списки, счётчики, баны (модель с внедрённым Database). */
    public function userQuery(): UserQuery;

    /** Запись пользователя: роли, баны, пароль, 2FA (модель с внедрённым Database). */
    public function user(): User;

    /** Записи: создание, изменение, удаление, адреса и токены (модель с внедрённым Database). */
    public function entry(): Entry;

    /** Админские выборки записей (модель с внедрённым Database). */
    public function entryAdminQuery(): EntryAdminQuery;

    /** Публичные выборки записей: лента, страницы, поиск, архив, похожие (модель с внедрённым Database). */
    public function entryQuery(): EntryQuery;

    /** Таксономии: категории и теги (модель с внедрённым Database). */
    public function taxonomy(): Taxonomy;

    /** Синхронизация рубрик и тегов записи с внедрённой Taxonomy. */
    public function entryTaxonomies(): EntryTaxonomies;

    /** Общий конвейер сохранения записи с зависимостями через конструктор. */
    public function entryPersistence(): EntryPersistence;

    /** События сохранения записи с зависимостями через конструктор. */
    public function entrySaveEvents(): EntrySaveEvents;

    /** Создание записи через конвейер сохранения. */
    public function entryCreator(): EntryCreator;

    /** Обновление записи через конвейер сохранения. */
    public function entryUpdater(): EntryUpdater;

    /** Сценарии сохранения записей админки с зависимостями через конструктор. */
    public function entryAdminService(EntryFormService $forms): EntryAdminService;

    /** Разбор и проверка форм записей с зависимостями через конструктор. */
    public function entryFormService(RequestContract $request, \Closure $translator): EntryFormService;

    /** Платёжное ядро с зависимостями через конструктор. */
    public function paymentService(): PaymentService;

    /** Аутентификация через внешних OAuth-провайдеров. */
    public function oauthService(): OAuthService;

    /** Уведомления на сайте с зависимостями через конструктор. */
    public function notify(): Notify;

    /** Данные главной страницы админки с зависимостями через конструктор. */
    public function dashboardService(?int $authorId = null): Dashboard;

    /** История версий записи с зависимостями через конструктор. */
    public function revisionAdminService(): RevisionAdminService;

    /** Исходящие Webmention с зависимостями через конструктор. */
    public function webmentionOutgoingService(): WebmentionOutgoingService;

    /** Входящие Webmention с зависимостями через конструктор. */
    public function webmentionService(): WebmentionService;

    /** Действия с комментарием по правилам CommentPolicy. */
    public function commentActionsService(CommentPolicy $policy): CommentActions;

    /**
     * Правила действий с комментарием для текущего зрителя.
     *
     * @param array<string, mixed>|null $viewer
     */
    public function commentPolicy(?array $viewer): CommentPolicy;

    /** Отчёт по качеству контента с зависимостями через конструктор. */
    public function contentAuditService(): ContentAudit;

    /** Загрузка изображения в медиатеку с зависимостями через конструктор. */
    public function mediaUploadService(): MediaUploadService;

    /** Разбор ссылки на запись для редактора. */
    public function entryLinkResolver(): EntryLinkResolver;

    /** Рендер EditorJS с общими хуками плагинов. */
    public function editorJsRenderer(): EditorJsRenderer;

    /** Санитайзер EditorJS с общими хуками плагинов. */
    public function editorJsSanitizer(): EditorJsSanitizer;

    /** Правила встраивания с общими хуками плагинов. */
    public function embedResolver(): EmbedResolver;

    /** Проверка готовности сайта с зависимостями через конструктор. */
    public function readinessService(): Readiness;

    /** Сбор и проверка формы настроек с зависимостями через конструктор. */
    public function settingsService(RequestContract $request, \Closure $translator): SettingsService;

    /** Экспорт контента с зависимостями через конструктор. */
    public function contentExportService(?string $root = null): ContentExport;

    /** Импорт архива контента с зависимостями через конструктор. */
    public function contentImportService(?string $root = null): ContentImport;

    /** Импорт WordPress WXR с зависимостями через конструктор. */
    public function wordpressImporter(int $fallbackAuthorId): WordPressImporter;

    /** Приём и уведомления комментариев с зависимостями через конструктор. */
    public function commentService(RequestContract $request, \Closure $translator): CommentService;

    /** Обслуживание сайта с зависимостями через конструктор. */
    public function maintenanceService(): Maintenance;

    /** Доступ к записям с учётом видимости и пароля. */
    public function entryAccess(): EntryAccess;

    /** Режим доступа к публичному сайту. */
    public function siteAccess(): SiteAccess;

    public function spamChecker(): \App\Services\Security\SpamChecker;

    public function captcha(): \App\Services\Security\Captcha;

    public function mailer(): \App\Services\Mail\Mailer;

    public function s3Storage(): \App\Services\Backup\S3Storage;

    public function accountMailer(): \App\Services\Auth\AccountMailer;

    /** Поля типов записей. */
    public function typeFields(): TypeFields;

    /** Страницы политики для GDPR/капчи. */
    public function legalPages(): LegalPages;

    /** Переводы записи для переключателя языков. */
    public function entryTranslations(): EntryTranslations;

    /** Выборка страницы ленты. */
    public function feedQuery(): FeedQuery;

    /** Инициализация и версия CSS-переменных темы. */
    public function themeVars(): ThemeVars;

    /** Учёт просмотров записи. */
    public function entryViews(): EntryViews;

    /** Выборка записей автора. */
    public function authorEntries(): AuthorEntries;

    /** Назначения модераторов разделов. */
    public function sectionModerators(): SectionModerators;

    /** Дополнительные поля профиля. */
    public function profileFields(): ProfileFields;

    /** Проверка и нормализация полей записи. */
    public function entryInput(): EntryInput;

    /** Вычисляемые представления записи: HTML, анонсы, сборка карточек. */
    public function entryContent(): EntryContent;

    /** Данные шаблона страницы записи. */
    public function entryViewData(): EntryViewData;

    /** Уведомления IndexNow о сохранении и удалении записей. */
    public function indexNow(): IndexNow;

    /** Версия движка и применённые миграции. */
    public function version(): Version;

    /** Баннер согласия на cookies. */
    public function consent(): Consent;

    public function analytics(): \App\Services\Analytics\Analytics;

    /** SEO-заголовки и описания страниц-списков. */
    public function listingSeo(): ListingSeo;

    /** Условие видимости записей в лентах и списках. */
    public function feedVisibility(): FeedVisibility;

    /** Реестр лент главной страницы. */
    public function feedRegistry(): FeedRegistry;

    /** Проверка прав по ролям. */
    public function gate(): Gate;

    /** Политика доступа к контенту. */
    public function contentPolicy(): ContentPolicy;

    /** Реестр ролей и назначений. */
    public function roleRegistry(): RoleRegistry;

    /** Журнал действий администраторов. */
    public function auditService(): Audit;

    /** Счётчик попыток RateLimit. */
    public function throttle(): Throttle;

    // ... //
}
