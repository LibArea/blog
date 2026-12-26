<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Bootstrap\Services\RequestIdInterface;
use App\Contracts\Request as RequestContract;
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
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostArchive;
use App\Models\PostAuthor;
use App\Models\PostAutosave;
use App\Models\PostFeedQuery;
use App\Models\PostMeta;
use App\Models\PostQuery;
use App\Models\PostRevision;
use App\Models\PostSearch;
use App\Models\PostSlug;
use App\Models\PostStats;
use App\Models\PostViewDaily;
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

    /** Сервис аутентификации: один экземпляр на запрос. */
    public function auth(): AuthService;

    /** Аналитические сводки по записям (модель с внедрённым Database). */
    public function postStats(): PostStats;

    /** История прежних адресов записей (модель с внедрённым Database). */
    public function postSlug(): PostSlug;

    /** Применённые миграции базы (модель с внедрённым Database). */
    public function migration(): Migration;

    /** Выборка страницы пользовательской ленты (модель с внедрённым Database). */
    public function postFeedQuery(): PostFeedQuery;

    /** Поиск по опубликованным записям (модель с внедрённым Database). */
    public function postSearch(): PostSearch;

    /** Дневная статистика просмотров (модель с внедрённым Database). */
    public function postViewDaily(): PostViewDaily;

    /** Архив, карта сайта и дата обновления публикаций (модель с внедрённым Database). */
    public function postArchive(): PostArchive;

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
    public function postAutosave(): PostAutosave;

    /** История версий записей (модель с внедрённым Database). */
    public function postRevision(): PostRevision;

    /** Модераторы разделов (модель с внедрённым Database). */
    public function sectionModerator(): SectionModerator;

    /** Попытки оплаты у внешнего провайдера (модель с внедрённым Database). */
    public function payment(): Payment;

    /** Заказы (донат, покупка записи) (модель с внедрённым Database). */
    public function paymentOrder(): PaymentOrder;

    /** Метаданные записей (модель с внедрённым Database). */
    public function postMeta(): PostMeta;

    /** Соавторы записей (модель с внедрённым Database). */
    public function postAuthor(): PostAuthor;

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
    public function post(): Post;

    /** Админские выборки записей (модель с внедрённым Database). */
    public function postAdminQuery(): PostAdminQuery;

    /** Публичные выборки записей: лента, страницы, поиск, архив, похожие (модель с внедрённым Database). */
    public function postQuery(): PostQuery;

    /** Таксономии: категории и теги (модель с внедрённым Database). */
    public function taxonomy(): Taxonomy;

    // ... //
}
