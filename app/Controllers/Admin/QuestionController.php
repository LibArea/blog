<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Security\ContentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка вопросов: очередь на проверку и публикация.
 *
 * Вопросы — тип записей `question`, поэтому живут в `posts`, а имя
 * и почта гостя — в `post_meta`. Ответы на вопросы — обычные комментарии
 * к записи этого типа, поэтому отдельного поля ответа и формы здесь нет.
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
        $managesAll = $this->container->contentPolicy()->canManageType('question', $userId);
        $authorId = $managesAll ? null : $userId;
        $sectionIds = $managesAll ? [] : $this->container->contentPolicy()->moderatedCategoryIds($userId);

        [$pager, $rows] = Paginator::load(
            $page,
            self::PER_PAGE,
            fn (int $limit, int $offset): array => $this->container->entryAdminQuery()->adminPage(
                'question',
                $query,
                $statusFilter,
                $limit,
                $offset,
                $authorId,
                $sectionIds
            )
        );

        $counts = $this->container->entryAdminQuery()->adminCounts('question', $authorId, $sectionIds);

        $questions = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $registeredName = trim((string) ($row['author_name'] ?? ''));
            $guestName = trim((string) $this->container->entryMeta()->get($id, 'question_name', ''));
            $row['author_name'] = $registeredName !== '' ? $registeredName : $guestName;

            $questions[] = array_merge($row, [
                // Текст вопроса виден модератору сразу: публичная страница для
                // pending/закрытого режима недоступна.
                'question_html' => $this->container->entryContent()->contentHtml($row),
                'preview_url' => $this->container->entry()->previewUrl($id),
            ]);
        }

        return $this->container->viewFinder()->render('admin/questions/index', [
            'title' => $this->t('admin.questions_title'),
            'active' => 'questions',
            'questions' => $questions,
            'status' => $status,
            'deleted' => $deleted,
            'query' => $query,
            'counts' => $counts,
            'pager' => $pager->toArray(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Опубликовать вопрос. */
    public function approve(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $this->container->entry()->setStatusMany([$id], 'published');
        $this->container->auditService()->log('question.approve', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.question_approved'));

        $this->container->appRedirect()->to(route('admin.questions.index'));
    }

    /** Снять с публикации и вернуть в черновики. */
    public function reject(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $this->container->entryAdminQuery()->setQuestionStatusDraft($id);
        $this->container->auditService()->log('question.reject', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.question_rejected'));

        $this->container->appRedirect()->to(route('admin.questions.index'));
    }

    /** Удалить вопрос в корзину. */
    public function destroy(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);

        $this->container->entry()->softDelete($id);
        $this->container->auditService()->log('question.delete', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.question_deleted'));

        $this->container->appRedirect()->to(route('admin.questions.index'));
    }

    /** Вернуть вопрос из корзины. */
    public function restore(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id, true);

        $this->container->entry()->restore($id);
        $this->container->auditService()->log('question.restore', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.question_restored'));

        $this->container->appRedirect()->to(route('admin.questions.index') . '?deleted=1');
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
        $deleted = $this->container->database()->transaction(function () use ($id): bool {
            $row = $this->container->entryAdminQuery()->lockRow($id);
            if (!is_array($row) || (string) ($row['type'] ?? '') !== 'question' || ($row['deleted_at'] ?? null) === null) {
                return false;
            }

            $this->container->entryMeta()->delete($id);
            $this->container->entryRevision()->deleteForPost($id);
            $this->container->entryAdminQuery()->deleteQuestionTrashed($id);

            return true;
        });

        if (!$deleted) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.question_purge_failed'));
            $this->container->appRedirect()->to(route('admin.questions.index') . '?deleted=1');

            return;
        }

        $this->container->auditService()->log('question.purge', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.question_purged'));

        $this->container->appRedirect()->to(route('admin.questions.index') . '?deleted=1');
    }

    /** Проверка: запись существует и это действительно вопрос. */
    private function guard(int $id, bool $allowDeleted = false): void
    {
        $type = $allowDeleted
            ? $this->container->entryAdminQuery()->typeOf($id)
            : $this->container->entryAdminQuery()->typeOfActive($id);

        if ($type !== 'question') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }
}
