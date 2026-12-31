<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts\Concerns;

use App\Models\Taxonomy;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use App\Services\Settings\BlogMode;

/**
 * Страница публикации с фронта: подписи, контекст пользователя и рендер шаблона.
 */
trait PublishPageTrait
{
    private const LABEL_KEYS = [
        'heading_default',
        'intro_default',
        'edit_heading',
        'edit_intro',
        'new_post',
        'home',
        'auth_notice_title',
        'auth_notice_text',
        'login',
        'no_rights_title',
        'no_rights_text',
        'email_unverified_title',
        'email_unverified_text',
        'account_link',
        'title_label',
        'title_placeholder',
        'slug_label',
        'slug_placeholder',
        'slug_hint',
        'excerpt_label',
        'excerpt_placeholder',
        'excerpt_hint',
        'content_label',
        'content_hint',
        'status_label',
        'status_draft',
        'status_published',
        'status_hint',
        'advanced_label',
        'advanced_hint',
        'category_label',
        'no_category',
        'tags_label',
        'tags_placeholder',
        'tags_hint',
        'submit',
        'save_changes',
        'saving',
        'open',
        'success_draft',
        'success_published',
        'success_updated',
        'error_title',
        'seo_label',
        'seo_title_label',
        'seo_title_placeholder',
        'seo_description_label',
        'seo_description_placeholder',
        'seo_description_hint',
        'cover_label',
        'cover_upload',
        'cover_remove',
        'cover_hint',
        'published_at_label',
        'published_at_hint',
        'preview',
        'delete',
        'delete_confirm',
        'success_scheduled',
        'success_deleted',
        'badge_scheduled',
        'coauthors_label',
        'coauthors_search_placeholder',
        'coauthors_search_aria',
        'coauthors_hint',
        'coauthors_not_found',
        'coauthors_empty',
        'price_label',
        'currency_label',
        'price_hint',
        'pinned_label',
        'pinned_hint',
        'comments_closed_label',
        'comments_closed_hint',
        'visibility_label',
        'visibility_public',
        'visibility_unlisted',
        'visibility_members',
        'visibility_private',
        'visibility_password',
        'visibility_hint',
        'password_label',
        'password_keep',
        'password_new',
        'password_remove',
        'password_hint',
    ];

    private const ERROR_KEYS = [
        'author_required',
        'not_found',
        'version_conflict',
        'csrf',
        'title_required',
        'title_too_long',
        'content_empty',
        'content_invalid',
        'content_too_big',
        'content_too_many_blocks',
        'content_no_blocks',
        'rate_limited',
        'seo_title_too_long',
        'seo_description_too_long',
        'cover_not_found',
        'published_at_invalid',
        'price_invalid',
        'password_required',
        'save_failed',
    ];

    /**
     * @param array<string, mixed> $params
     */
    private function renderPage(array $params = []): string
    {
        $settings = $this->pluginSettings();
        $labels = $this->labels();

        $heading = trim((string) $settings->get('heading', ''));
        if ($heading === '') {
            $heading = $labels['heading_default'];
        }

        $intro = trim((string) $settings->get('intro', ''));
        if ($intro === '') {
            $intro = $labels['intro_default'];
        }

        $defaults = [
            'title' => $heading,
            'heading' => $heading,
            'intro' => $intro,
            'labels' => $labels,
            'seo' => ['title' => $heading, 'description' => $intro, 'robots' => 'noindex, nofollow'],
            'csrf' => $this->csrfToken(),
            'logged_in' => false,
            'can_publish' => false,
            'email_unverified' => false,
            'can_media' => false,
            'paid_posts_enabled' => BlogMode::paidPostsEnabled(),
            'categories' => [],
            'form' => [
                'title' => '',
                'slug' => '',
                'excerpt' => '',
                'status' => 'draft',
                'category_id' => 0,
                'tags' => '',
                'cover_id' => 0,
                'seo_title' => '',
                'seo_description' => '',
                'published_at' => '',
                'co_author_ids' => [],
                'price' => '',
                'currency' => 'RUB',
                'is_pinned' => false,
                'comments_closed' => false,
                'visibility' => 'public',
            ],
            'co_author_users' => [],
            'has_password' => false,
            'cover_url' => '',
            'initial_json' => '{"time":0,"blocks":[]}',
            'errors' => [],
            'success' => null,
            'published_slug' => null,
            'preview_url' => null,
            'mode' => 'create',
            'post_id' => 0,
            'post_version' => 1,
            // Редактор занимает всю ширину основной колонки: боковая колонка темы
            // не нужна, а ограничение ширины одиночной страницы снимается.
            'hide_sidebar' => true,
            'wide_content' => true,
        ];

        $data = array_merge($defaults, $params);

        return $this->renderPlugin('publish', $data);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function pageData(array $user, ?string $locale = null): array
    {
        return [
            'logged_in' => true,
            'can_publish' => $this->canPublish($user),
            'can_media' => $this->canMedia($user),
            'paid_posts_enabled' => BlogMode::paidPostsEnabled(),
            'categories' => $this->categories($locale),
            'co_author_users' => $this->coauthorUsers(),
        ];
    }

    /** @param array<string, mixed> $user */
    private function canPublish(array $user): bool
    {
        $id = (int) ($user['id'] ?? 0);

        return $id > 0
            && ($this->container->gate()->allows($id, 'content.create', $user) || $this->container->gate()->allows($id, 'content.edit', $user));
    }

    /** @param array<string, mixed> $user */
    private function canMedia(array $user): bool
    {
        $id = (int) ($user['id'] ?? 0);

        return $id > 0
            && ($this->container->gate()->allows($id, 'media.manage', $user) || $this->container->gate()->allows($id, 'media.upload', $user));
    }

    /**
     * Допустимый cover_id: media.manage — любой файл, media.upload — свой,
     * ранее установленная обложка записи сохраняется.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $existing
     */
    private function allowedCoverId(array $user, int $coverId, ?array $existing = null): int
    {
        if ($coverId < 1) {
            return 0;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return 0;
        }

        if ($this->container->gate()->allows($userId, 'media.manage', $user)) {
            return $coverId;
        }

        $media = $this->container->media()->find($coverId);
        if ($media === null) {
            return 0;
        }

        if ($this->container->gate()->allows($userId, 'media.upload', $user)
            && (int) ($media['user_id'] ?? 0) === $userId) {
            return $coverId;
        }

        if ($existing !== null && (int) ($existing['cover_id'] ?? 0) === $coverId) {
            return $coverId;
        }

        return 0;
    }

    /**
     * Пользователи для выбора соавторов — в том же виде, что и в админке.
     *
     * @param list<int> $includeIds
     * @return list<array{id:int,username:string,role:string}>
     */
    private function coauthorUsers(array $includeIds = []): array
    {
        $users = [];
        foreach ($this->container->userQuery()->forCoauthorPicker($includeIds) as $row) {
            $users[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'role' => RoleRegistry::label((string) $row['role']),
            ];
        }

        return $users;
    }

    /** @return list<array{id:int,name:string}> */
    private function categories(?string $locale = null): array
    {
        $categories = [];

        foreach ($this->container->taxonomy()->all(Taxonomy::CATEGORY, $locale) as $category) {
            $categories[] = [
                'id' => (int) ($category['id'] ?? 0),
                'name' => (string) ($category['name'] ?? ''),
            ];
        }

        return $categories;
    }

    /**
     * @return array<string, mixed>
     */
    private function labels(): array
    {
        $labels = $this->translateKeys(self::LABEL_KEYS);
        $labels['errors'] = $this->translateKeys(self::ERROR_KEYS, 'errors');

        return $labels;
    }
}
