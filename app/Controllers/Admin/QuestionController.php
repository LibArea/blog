<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\PostAdminQuery;
use App\Models\Post;
use App\Models\PostContent;
use App\Models\PostMeta;
use App\Models\PostAuthor;
use App\Models\UserQuery;
use App\Services\Admin\TypeFields;
use App\Services\Auth\AuthService;
use App\Services\Security\Gate;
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
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);

        $deleted = (string) ($this->request()->get('deleted')?->asString('')) === '1';

        $query = trim((string) ($this->request()->get('q')?->asString('') ?: ''));

        $statusFilter = $deleted ? 'deleted' : ($status !== '' ? $status : 'all');

        // Список контента общий для всех типов: фильтры и пагинация — в модели.
        $authorId = Gate::allowsCurrent(PostTypes::capability('question')) ? null : (new AuthService())->id();

        [$pager, $rows] = Paginator::load(
            $page,
            self::PER_PAGE,
            static fn (int $limit, int $offset): array => PostAdminQuery::adminPage(
                'question',
                $query,
                $statusFilter,
                $limit,
                $offset,
                $authorId
            )
        );

        $counts = PostAdminQuery::adminCounts('question', $authorId);

        $questions = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $fields = TypeFields::values('question', $id);

            $questions[] = $row + [
                'author_name' => (string) PostMeta::get($id, 'question_name', ''),
                'fields' => $fields,
                'has_answer' => (string) ($fields['question_answer'] ?? '') !== '',
                // Текст вопроса виден модератору сразу: публичная страница для
                // pending/закрытого режима недоступна.
                'question_html' => PostContent::contentHtml($row),
                'preview_url' => '/preview/' . $id . '/' . Post::previewToken($id),
            ];
        }

        $coAuthorIds = [];
        foreach (PostAuthor::forPosts(array_map(static fn (array $q): int => (int) $q['id'], $questions)) as $postId => $authors) {
            $coAuthorIds[(int) $postId] = array_map(static fn (array $a): int => (int) $a['id'], $authors);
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
            'coAuthorUsers' => UserQuery::forAdminPage('', 500, 0)[0],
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
        $this->guardCsrf();

        Post::setStatusMany([$id], 'published');
        Audit::log('question.approve', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_approved'));

        Redirect::to('/admin/questions');
    }

    /** Снять с публикации и вернуть в черновики. */
    public function reject(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);
        $this->guardCsrf();

        Db::run(
            "UPDATE `posts` SET `status` = 'draft', `updated_at` = NOW(), `version` = `version` + 1
             WHERE `id` = ? AND `type` = 'question'",
            [$id]
        );
        Audit::log('question.reject', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_rejected'));

        Redirect::to('/admin/questions');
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
        $this->guardCsrf();

        $input = [];
        foreach (array_keys(PostTypes::fields('question')) as $name) {
            $input[$name] = (string) $this->request()->post($name)->asString();
        }

        $saved = TypeFields::save('question', $id, $input);

        $ownerId = (int) Db::run(
            "SELECT `author_id` FROM `posts` WHERE `id` = ? AND `type` = 'question' LIMIT 1",
            [$id]
        )->fetchColumn();
        PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), $ownerId);

        if ((string) ($saved['question_answer'] ?? '') !== '') {
            Post::setStatusMany([$id], 'published');
        }

        Audit::log('question.answer', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_answered'));

        Redirect::to('/admin/questions');
    }

    /** Удалить вопрос в корзину. */
    public function destroy(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id);
        $this->guardCsrf();

        Post::softDelete($id);
        Audit::log('question.delete', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_deleted'));

        Redirect::to('/admin/questions');
    }

    /** Вернуть вопрос из корзины. */
    public function restore(int $id): void
    {
        $this->authorizeType('question');
        $this->guard($id, true);
        $this->guardCsrf();

        Post::restore($id);
        Audit::log('question.restore', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_restored'));

        Redirect::to('/admin/questions?deleted=1');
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
        $this->guardCsrf();

        // Блокируем строку и проверяем состояние корзины заново в транзакции:
        // устаревшая форма не должна удалить метаданные уже восстановленного вопроса.
        $deleted = Db::transaction(function () use ($id): bool {
            $row = Db::run('SELECT `type`, `deleted_at` FROM `posts` WHERE `id` = ? FOR UPDATE', [$id])->fetch();
            if (!is_array($row) || (string) ($row['type'] ?? '') !== 'question' || ($row['deleted_at'] ?? null) === null) {
                return false;
            }

            PostMeta::delete($id);
            Db::run("DELETE FROM `post_revisions` WHERE `post_id` = ?", [$id]);
            Db::run("DELETE FROM `posts` WHERE `id` = ? AND `type` = 'question' AND `deleted_at` IS NOT NULL", [$id]);

            return true;
        });

        if (!$deleted) {
            Session::setFlash('admin_error', $this->t('admin.question_purge_failed'));
            Redirect::to('/admin/questions?deleted=1');

            return;
        }

        Audit::log('question.purge', 'post', $id);
        Session::setFlash('admin', $this->t('admin.question_purged'));

        Redirect::to('/admin/questions?deleted=1');
    }
    /** Проверка CSRF для POST-действий над вопросом. */
    private function guardCsrf(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to('/admin/questions');
        }
    }

    /** Проверка: запись существует и это действительно вопрос. */
    private function guard(int $id, bool $allowDeleted = false): void
    {
        $sql = 'SELECT `type` FROM `posts` WHERE `id` = ?' . ($allowDeleted ? '' : ' AND `deleted_at` IS NULL') . ' LIMIT 1';
        $type = Db::run($sql, [$id])->fetchColumn();

        if ($type !== 'question') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
    }
}
