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
use App\Services\Auth\AuthService;
use App\Services\Content\EntryCreator;
use App\Services\Content\EntryPersistence;
use App\Services\Content\EntrySaveEvents;
use App\Services\Content\EntryTaxonomies;
use App\Services\Content\EntryUpdater;
use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use App\Services\Settings\TypedSettings;
use App\Services\Themes\ThemeManager;
use App\Services\Themes\ViewFinder;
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

    // ... //
}
