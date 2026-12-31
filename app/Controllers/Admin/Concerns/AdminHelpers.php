<?php

declare(strict_types=1);

namespace App\Controllers\Admin\Concerns;

use App\Controllers\Concerns\PaginationInput;
use App\Controllers\Concerns\Translates;
use App\Models\HlebRequestAdapter;
use App\Services\Admin\EntryFormService;
use App\Services\Auth\AuthService;
use App\Services\Content\EntryTypes;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\Locales;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\Throttle;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;

/**
 * Общие помощники контроллеров админки: перевод, JSON, рендер.
 */
trait AdminHelpers
{
    use PaginationInput;
    use Translates;

    /**
     * Разбор форм записи: валидация, таксономии, контент.
     *
     * Единая фабрика для контроллеров постов, страниц и типов записей.
     */
    protected function forms(): EntryFormService
    {
        return $this->container->entryFormService(
            new HlebRequestAdapter($this->request()),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        );
    }

    /**
     * Право на управление типом записи.
     *
     * Раздел админки закрыт правом типа ещё в AdminMiddleware, но действие
     * с конкретной записью нужно проверять отдельно: иначе редактор с правом
     * на вопросы мог бы открыть `/admin/entries/{id}` с id вопроса.
     */
    protected function authorizeType(string $type): void
    {
        if (!$this->container->contentPolicy()->canManageType($type, (int) ($this->container->auth())->id())) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** Можно ли создать запись типа: право типа или право на создание своего. */
    protected function canCreateType(string $type): bool
    {
        return $this->container->contentPolicy()->canCreateType($type, (int) ($this->container->auth())->id());
    }

    /** Проверка права на создание записи типа. */
    protected function authorizeCreate(string $type): void
    {
        if (!$this->canCreateType($type)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Ограничение частоты создания записей: не больше 20 за 10 минут на пользователя.
     * При превышении — флеш и редирект на форму создания.
     */
    protected function allowCreateRate(string $type, string $back): bool
    {
        $userId = (int) ($this->container->auth())->id();

        if ($userId < 1 || $this->container->throttle()->attempt('content.create.' . $type . ':' . $userId, 20, 600)) {
            return true;
        }

        $this->container->appSession()->setFlash('admin_error', $this->t('admin.create_rate_limited'));
        $this->container->appRedirect()->to($back);

        return false;
    }

    /**
     * Можно ли управлять конкретной записью.
     *
     * Чужая запись требует права типа (редактор, админ). Свою можно
     * править с `content.create` — так работает автор без права на чужие.
     *
     * @param array<string, mixed> $post
     */
    protected function canManagePost(array $post): bool
    {
        return $this->container->contentPolicy()->canManagePost($post, (int) ($this->container->auth())->id());
    }

    /**
     * Файлы медиа для формы записи: media.manage видит все, остальные — свои.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function mediaListForForm(int $limit = 200): array
    {
        $ownerId = $this->container->gate()->allowsCurrent('media.manage')
            ? null
            : (int) ($this->container->auth())->id();

        return $this->container->media()->all($limit, 0, $ownerId);
    }

    /**
     * Допустимый cover_id: media.manage — любой файл, media.upload — только
     * свой, остальным разрешено сохранить уже установленную обложку записи.
     *
     * @param array<string, mixed>|null $existing
     */
    protected function filterCoverId(?int $coverId, ?array $existing = null): ?int
    {
        if ($coverId === null || $coverId < 1) {
            return null;
        }

        $media = $this->container->media()->find($coverId);
        if ($media === null) {
            return null;
        }

        if ($this->container->gate()->allowsCurrent('media.manage')) {
            return $coverId;
        }

        $userId = (int) ($this->container->auth())->id();
        if ($this->container->gate()->allowsCurrent('media.upload')
            && (int) ($media['user_id'] ?? 0) === $userId) {
            return $coverId;
        }

        if ($existing !== null && (int) ($existing['cover_id'] ?? 0) === $coverId) {
            return $coverId;
        }

        return null;
    }

    /** @param array<string, mixed> $post */
    protected function authorizePost(array $post): void
    {
        if (!$this->canManagePost($post)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Доступ к модерации записи (одобрение/отклонение очереди): право типа
     * или модератор раздела. Право content.create на свои записи не даёт
     * одобрять собственную очередь.
     *
     * @param array<string, mixed> $post
     */
    protected function authorizeModeration(array $post): void
    {
        if (!$this->container->contentPolicy()->canModeratePost($post, (int) ($this->container->auth())->id())) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /** Право на управление записью по её id, включая записи в корзине. */
    protected function authorizeRecord(int $id): void
    {
        $row = $this->container->entryAdminQuery()->accessRow($id);
        if ($row === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (!$this->canManagePost($row)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }
    }

    /**
     * Право на управление записью по id с проверкой ожидаемого типа.
     *
     * Раздел админки закрыт правом своего типа, но id в запросе может
     * принадлежать другому типу: такая запись считается не найденной.
     *
     * @return array{id:int,type:string,author_id:int}
     */
    protected function authorizeRecordOfType(int $id, string $type): array
    {
        $row = $this->container->entryAdminQuery()->accessRow($id);
        if ($row === null || $row['type'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (!$this->canManagePost($row)) {
            throw new Http403ForbiddenException($this->t('error.403.title'));
        }

        return $row;
    }

    /**
     * Разбор параметров списка записей в админке.
     *
     * Единая логика для постов и записей произвольных типов: страница, поиск,
     * статус, ограничение по автору — если роль не управляет всеми записями типа.
     * Модератору раздела дополнительно отдаются id его категорий: список тогда
     * показывает и записи из его разделов, и свои.
     *
     * @return array{page:int, offset:int, query:string, status:string, authorId:?int, sectionIds:list<int>, managesAll:bool}
     */
    protected function adminListParams(string $type, int $limit): array
    {
        $page = $this->pageNumber();
        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        $status = (string) ($this->request()->get('status')?->asString() ?: 'all');

        if (!in_array($status, ['all', 'published', 'scheduled', 'draft', 'pending', 'deleted'], true)) {
            $status = 'all';
        }

        $userId = (int) ($this->container->auth())->id();
        $managesAll = $this->container->contentPolicy()->canManageType($type, $userId);

        return [
            'page' => $page,
            'offset' => ($page - 1) * $limit,
            'query' => $query,
            'status' => $status,
            'authorId' => $managesAll ? null : $userId,
            'sectionIds' => $managesAll ? [] : $this->container->contentPolicy()->moderatedCategoryIds($userId),
            'managesAll' => $managesAll,
        ];
    }


    /**
     * Общий контекст формы записи: CSRF-токен и соавторы.
     *
     * @param int|null $id id редактируемой записи; null — форма создания
     * @return array{csrf:string, coAuthorUsers:array<int, array<string, mixed>>, coAuthorIds:list<int>}
     */
    protected function contentFormContext(?int $id = null): array
    {
        $coAuthorIds = $id === null
            ? []
            : array_map(static fn (array $a): int => (int) $a['id'], $this->container->entryAuthor()->forPost($id));

        return [
            'csrf' => Csrf::token(),
            'coAuthorUsers' => $this->container->userQuery()->forCoauthorPicker($coAuthorIds),
            'coAuthorIds' => $coAuthorIds,
        ];
    }


    /**
     * Языковой фильтр списка админки.
     *
     * При включённых переводах без параметра показываем язык сайта по
     * умолчанию; all — явный выбор всех языков. Без переводов фильтра нет.
     */
    protected function adminLocaleFilter(): string
    {
        if (!ContentI18n::enabled() || count(ContentI18n::contentLocales()) < 2) {
            return '';
        }

        $param = $this->request()->get('locale');
        if ($param === null || $param->value() === null) {
            return ContentI18n::defaultLocale();
        }

        $raw = trim((string) $param->asString());
        if ($raw === '' || strtolower($raw) === 'all') {
            return 'all';
        }
        if (strtolower($raw) === 'missing') {
            return 'missing';
        }

        $canonical = Locales::canonical($raw);
        if ($canonical !== null && in_array($canonical, ContentI18n::contentLocales(), true)) {
            return $canonical;
        }

        return ContentI18n::defaultLocale();
    }

    /**
     * Адрес списка с явно указанным языком.
     *
     * Фильтр по умолчанию — язык сайта, поэтому без `?locale=` сохранённый или
     * удалённый элемент пропадает из списка, отфильтрованного по другому языку.
     * При выключенных переводах параметр не добавляется: он там не используется.
     */
    protected function adminLocaleUrl(string $base, ?string $locale): string
    {
        if (!ContentI18n::enabled() || count(ContentI18n::contentLocales()) < 2) {
            return $base;
        }

        $canonical = Locales::canonical((string) $locale);
        if ($canonical === null || !in_array($canonical, ContentI18n::contentLocales(), true)) {
            return $base;
        }

        return $base . (str_contains($base, '?') ? '&' : '?') . 'locale=' . rawurlencode($canonical);
    }

    /**
     * Контекст перевода для формы записи или страницы.
     *
     * @param array<string, mixed>|null $item текущая запись (null — создание)
     * @return array<string, mixed>
     */
    protected function translationContext(?array $item = null): array
    {
        $enabled = ContentI18n::enabled();
        $default = ContentI18n::defaultLocale();
        $locale = Locales::canonical((string) ($item['locale'] ?? '')) ?? $default;
        $group = (string) ($item['translation_group'] ?? '');
        $type = (string) ($item['type'] ?? '');

        $translations = $enabled && $group !== '' && $type !== ''
            ? $this->container->entryAdminQuery()->translationsForGroup($group, $type)
            : [];
        $byLocale = [];
        foreach ($translations as $translation) {
            $byLocale[(string) $translation['locale']] = $translation;
        }

        return [
            'translationsEnabled' => $enabled,
            'contentLocales' => ContentI18n::contentLocales(),
            'contentDefaultLocale' => $default,
            'contentLocale' => $locale,
            'translations' => $translations,
            'translationsByLocale' => $byLocale,
        ];
    }

    /**
     * JSON-ответ.
     *
     * @param array<string, mixed> $data
     */
    protected function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"success":0}';
    }


    /**
     * Рендер внутри layout админки с проверкой прав администратора.
     *
     * @param array<string, mixed> $params
     */
    protected function adminRender(string $template, array $params = []): string
    {
        return $this->container->viewFinder()->render($template, $params);
    }

}
