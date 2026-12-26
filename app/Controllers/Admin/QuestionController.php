<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\PostContent;
use App\Services\Admin\TypeFields;
use App\Services\Auth\AuthService;
use App\Services\Security\Gate;
use App\Services\Security\ContentPolicy;
use App\Services\Content\PostTypes;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка вопросов: очередь на проверку, ответ автора, публикация.
 *
 * Вопросы — тип записей `question`, поэтому живут в `posts`, а их поля —
 * в `post_meta`. Отдельного хранилища нет: иначе лента, поиск и карта сайта
 * не увидели бы их без дублирования кода.
 */
final class QuestionController extends Controller
{
    use AdminHelpers;

    private const PER_PAGE = 20;

    /** Список вопросов с фильтром по статусу. */
    public function index(): string
    {
        $status = (string) ($this->request()->get('status')?->asString('') ?: '');
        $status = in_array($status, ['pending', 'published', 'draft'], true) ? $status : '';
        $page = $this->pageNumber();

        $deleted = (string) ($this->request()->get('deleted')?->asString('')) === '1';

        $query = trim((string) ($this->request()->get('q')?->asString('') ?: ''));

        $statusFilter = $deleted ? 'deleted' : ($status !== '' ? $status : 'all');

        // Список контента общий для всех типов: фильтры и пагинация — в модели.
        $userId = (int) ($this->container->auth())->id();
        $managesAll = ContentPolicy::canManageType('question', $userId);
        $authorId = $managesAll ? null : $userId;
        $sectionIds = $managesAll ? [] : ContentPolicy::moderatedCategoryIds($userId);

        [$pager, $rows] = Paginator::load(
            $page,
            self::PER_PAGE,
            fn (int $limit, int $offset): array => $this->container->postAdminQuery()->adminPage(
                'question',
                $query,
                $statusFilter,
                $limit,
                $offset,
                $authorId,
                $sectionIds
            )
        );

        $counts = $this->container->postAdminQuery()->adminCounts('question', $authorId, $sectionIds);

        $questions = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $fields = TypeFields::values('question', $id);
            $registeredName = trim((string) ($row['author_name'] ?? ''));
            $guestName = trim((string) $this->container->postMeta()->get($id, 'question_name', ''));
            $row['author_name'] = $registeredName !== '' ? $registeredName : $guestName;

            $questions[] = array_merge($row, [
                'fields' => $fields,
                'has_answer' => (string) ($fields['question_answer'] ?? '') !== '',
                // Текст вопроса виден модератору сразу: публичная страница для
                // pending/закрытого режима недоступна.
                'question_html' => PostContent::contentHtml($row),
                'preview_url' => $this->container->post()->previewUrl($id),
            ]);
        }

        $coAuthorIds = [];
        $allCoAuthorIds = [];
        foreach ($this->container->postAuthor()->forPosts(array_map(static fn (array $q): int => (int) $q['id'], $questions)) as $postId => $authors) {
            $coAuthorIds[(int) $postId] = array_map(static fn (array $a): int => (int) $a['id'], $authors);
            foreach ($coAuthorIds[(int) $postId] as $authorId) {
                $allCoAuthorIds[$authorId] = $authorId;
            }
        }

        return $this->container->viewFinder()->render('admin/questions/index', [
            'title' => $this->t('admin.questions_title'),
            'active' => 'questions',
            'questions' => $questions,
            'status' => $status,
            'deleted' => $deleted,
            'query' => $query,
            'counts' => $counts,
            'fieldDefs' => PostTypes::fields('question'),
            'coAuthorUsers' => $this->container->userQuery()->forCoauthorPicker(array_values($allCoAuthorIds)),
            'coAuthorIds' => $coAuthorIds,
            'pager' => $pager->toArray(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Опубликовать вопрос. */
    public function approve(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $this->container->post()->setStatusMany([$id], 'published');
        Audit::log('question.approve', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_approved'));

        Redirect::to(route('admin.questions.index'));
    }

    /** Снять с публикации и вернуть в черновики. */
    public function reject(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $this->container->postAdminQuery()->setQuestionStatusDraft($id);
        Audit::log('question.reject', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_rejected'));

        Redirect::to(route('admin.questions.index'));
    }

    /**
     * Сохранить поля типа (описаны в config/post_types.php).
     *
     * Заполненный ответ публикует вопрос: пока ответа нет, он остаётся в очереди.
     */
    public function saveFields(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $input = [];
        foreach (array_keys(PostTypes::fields('question')) as $name) {
            $input[$name] = (string) $this->request()->post($name)->asString();
        }

        $saved = TypeFields::save('question', $id, $input);

        $ownerId = $this->container->postAdminQuery()->authorIdOf($id);
        $this->container->postAuthor()->sync($id, (array) $this->request()->post('co_authors')->value(), $ownerId);

        if ((string) ($saved['question_answer'] ?? '') !== '') {
            $this->container->post()->setStatusMany([$id], 'published');
        }

        Audit::log('question.answer', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_answered'));

        Redirect::to(route('admin.questions.index'));
    }

    /** Удалить вопрос в корзину. */
    public function destroy(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $this->container->post()->softDelete($id);
        Audit::log('question.delete', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_deleted'));

        Redirect::to(route('admin.questions.index'));
    }

    /** Вернуть вопрос из корзины. */
    public function restore(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id, true);

        $this->container->post()->restore($id);
        Audit::log('question.restore', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_restored'));

        Redirect::to(route('admin.questions.index') . '?deleted=1');
    }

    /**
     * Окончательное удаление: запись и её метаданные.
     *
     * Только из корзины — случайное удаление не должно сносить данные сразу.
     */
    public function purge(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id, true);

        // Блокируем строку и проверяем состояние корзины заново в транзакции:
        // устаревшая форма не должна удалить метаданные уже восстановленного вопроса.
        $deleted = Db::transaction(function () use ($id): bool {
            $row = $this->container->postAdminQuery()->lockRow($id);
            if (!is_array($row) || (string) ($row['type'] ?? '') !== 'question' || ($row['deleted_at'] ?? null) === null) {
                return false;
            }

            $this->container->postMeta()->delete($id);
            $this->container->postRevision()->deleteForPost($id);
            $this->container->postAdminQuery()->deleteQuestionTrashed($id);

            return true;
        });

        if (!$deleted) {
            Session::setFlash('admin_error', $this->t('admin.question_purge_failed'));
            Redirect::to(route('admin.questions.index') . '?deleted=1');

            return;
        }

        Audit::log('question.purge', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_purged'));

        Redirect::to(route('admin.questions.index') . '?deleted=1');
    }

    /** Проверка: запись существует и это действительно вопрос. */
    private function guard(int $id, bool $allowDeleted = false): void
    {
        $type = $allowDeleted
            ? $this->container->postAdminQuery()->typeOf($id)
            : $this->container->postAdminQuery()->typeOfActive($id);

        if ($type !== 'question') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }
}
