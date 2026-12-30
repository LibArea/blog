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
use App\Services\Webmention\WebmentionOutgoingService;
use App\Services\Plugins\PluginManager;
use App\Services\Settings\TypedSettings;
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
            new WebmentionOutgoingService(),
        );
    }

    /** Создание записи через конвейер сохранения. */
    final public function entryCreator(): EntryCreator
    {
        return new EntryCreator($this->entryPersistence(), $this->entrySaveEvents());
    }

    /** Обновление записи через конвейер сохранения. */
    final public function entryUpdater(): EntryUpdater
    {
        return new EntryUpdater($this->entryAdminQuery(), $this->entryPersistence(), $this->entrySaveEvents());
    }

    // ... //
}
