<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\Comment;
use App\Models\EntryAuthor;
use App\Models\EntryContent;
use App\Models\EntryMeta;
use App\Models\EntryQuery;
use App\Models\Reaction;
use App\Models\Subscription;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Models\Webmention;
use App\Services\Auth\AuthService;
use App\Services\Comments\CommentOrder;
use App\Services\Comments\CommentPolicy;
use App\Services\EditorJsRenderer;
use App\Services\Hooks\Hooks;
use App\Services\Hooks\HookManager;
use App\Services\Payments\DonationSettings;
use App\Services\Profile\DonationUrl;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Settings\BlogMode;
use App\Services\Security\Gate;
use App\Services\Settings\TypedSettings;

/**
 * Данные шаблона страницы записи: контент и SEO, комментарии с правами
 * и реакциями, похожие записи, метки, упоминания и переводы.
 *
 * Сборка вынесена из EntryController, чтобы её можно было проверить тестом
 * без HTTP-запроса.
 */
final class EntryViewData
{
    public function __construct(
        private readonly HookManager $hooks,
        private readonly TypedSettings $settings,
        private readonly UserQuery $userQuery,
        private readonly User $user,
        private readonly EditorJsRenderer $editorJsRenderer,
        private readonly EntryContent $entryContent,
        private readonly Comment $comment,
        private readonly AuthService $auth,
        private readonly Subscription $subscription,
        private readonly Reaction $reaction,
        private readonly EntryMeta $entryMeta,
        private readonly EntryAuthor $entryAuthor,
        private readonly EntryQuery $entryQuery,
        private readonly Taxonomy $taxonomy,
        private readonly Webmention $webmention,
        private readonly EntryTranslations $entryTranslations,
        private readonly Gate $gate,
    ) {
    }

    /**
     * @param array<string, mixed> $post запись после сборки карточки (EntryContent::decorate())
     * @param string $commentsSortParam сырое значение параметра ?comments=
     * @return array<string, mixed> переменные шаблона
     */
    public function build(array $post, string $commentsSortParam = ''): array
    {
        $hooks = $this->hooks;
        $settings = $this->settings;
        $postId = (int) $post['id'];
        $postType = (string) ($post['type'] ?? 'post');

        $authorId = (int) ($post['author_id'] ?? 0);
        $author = null;
        if ($authorId > 0) {
            $authorRow = $this->userQuery->findById($authorId);
            if ($authorRow !== null) {
                $author = $authorRow;
                $author['avatar_path'] = (string) ($post['author_avatar_path'] ?? '');
                $author['about'] = $this->user->about($authorRow);
            }
        }
        $isCollective = BlogMode::isCollective();
        $authorDonateUrl = $isCollective && $author !== null
            && DonationSettings::mode() === DonationSettings::AUTHOR
            ? DonationUrl::display((string) ($author['donate_url'] ?? ''))
            : '';

        $content = (new Shortcodes($hooks))->expand(
            (string) $hooks->applyFilters(Hooks::FILTER_ENTRY_CONTENT, $this->entryContent->contentHtml($post), $post),
            $post
        );
        $postTitle = (string) $hooks->applyFilters(Hooks::FILTER_ENTRY_TITLE, (string) $post['title'], $post);

        $rawContent = (string) ($post['content_json'] ?? '');
        $renderer = $this->editorJsRenderer;

        $approved = $this->comment->approvedForPost($postId);
        $commentsMode = $settings->value('comments.mode') === 'flat' ? 'flat' : 'threaded';
        $commentsSort = trim($commentsSortParam) !== ''
            ? CommentOrder::normalize($commentsSortParam)
            : EntryTypes::commentsSort($postType);
        $authService = $this->auth;
        $commentsEnabled = $settings->flag('comments.enabled')
            && EntryTypes::hasComments($postType);
        $commentsClosed = (int) ($post['comments_closed'] ?? 0) === 1;
        $commentsGuests = $settings->flag('comments.guests_allowed');
        $canReply = $authService->check() && $commentsEnabled && !$commentsClosed;
        $viewerId = $authService->id();
        $authorSubscribed = $viewerId !== null && $authorId > 0
            && isset($this->subscription->subscribedTargets($viewerId, Subscription::AUTHOR, [$authorId])[$authorId]);

        $rootIds = $this->comment->rootIdsFor($approved);
        $subscribedRoots = [];
        if ($commentsMode !== 'flat' && $viewerId !== null && $approved !== []) {
            $subscribedRoots = $this->subscription->subscribedTargets(
                $viewerId,
                Subscription::COMMENT_THREAD,
                array_values(array_unique(array_values($rootIds)))
            );
        }

        // Режим реакций у постов и комментариев настраивается отдельно.
        $canReact = $viewerId !== null || $settings->flag('reactions.guests');
        $reactionMode = ReactionSettings::mode('post');
        $reactionKinds = ReactionSettings::kinds('post');
        $reactionsEnabled = $reactionMode !== ReactionSettings::OFF && $canReact;
        $commentReactionKinds = ReactionSettings::kinds('comment');
        $reactionCounts = [];
        $reactionActor = null;
        $reactionModel = $this->reaction;

        if ($reactionsEnabled) {
            $reactionCounts = $reactionModel->countsForTarget('post', $postId);
            $reactionActor = $reactionModel->actorKind('post', $postId, ActorKey::forVisitor($viewerId));
        }

        // Права считает сервер: тема только показывает кнопки.
        $viewer = $authService->check() ? $authService->user() : null;
        $policy = new CommentPolicy($viewer, $this->user, $this->entryAuthor, $this->gate);
        $bestEnabled = EntryTypes::hasBestAnswer($postType);
        $authorEmail = '';
        if ($bestEnabled) {
            $emailMeta = EntryTypes::authorEmailMeta($postType);
            if ($emailMeta !== '') {
                $authorEmail = (string) $this->entryMeta->get($postId, $emailMeta, '');
            }
        }
        $canMarkBest = $bestEnabled && $policy->canMarkBest($post, $authorEmail);
        foreach ($approved as &$commentRow) {
            $commentId = (int) $commentRow['id'];
            $rootId = $rootIds[$commentId] ?? $commentId;

            $commentRow['can_edit'] = $policy->canEdit($commentRow);
            $commentRow['can_delete'] = $policy->canDelete($commentRow)
                && !$policy->authorDeleteBlockedByReplies($commentRow, $approved);
            $commentRow['can_moderate'] = $policy->canModerate();
            $commentRow['is_author'] = $policy->isAuthor($commentRow);
            $commentRow['thread_root_id'] = $rootId;
            $commentRow['can_subscribe'] = $commentsMode !== 'flat' && $viewerId !== null;
            $commentRow['viewer_subscribed'] = isset($subscribedRoots[$rootId]);
            $commentRow['is_best'] = (int) ($commentRow['is_best'] ?? 0) === 1;
            $commentRow['can_mark_best'] = $canMarkBest
                && empty($commentRow['deleted_at'])
                && (string) ($commentRow['status'] ?? '') === \App\Models\Comment::STATUS_APPROVED;
        }
        unset($commentRow);

        $commentsReactions = ReactionSettings::enabled('comment') && $canReact;
        if (($commentsReactions || $commentsSort === CommentOrder::BEST) && $approved !== []) {
            $commentIds = array_map(static fn (array $c): int => (int) $c['id'], $approved);
            $counts = $reactionModel->countsForTargets('comment', $commentIds);
            $mine = $commentsReactions
                ? $reactionModel->actorKindsFor('comment', $commentIds, ActorKey::forVisitor($viewerId))
                : [];
            foreach ($approved as &$c) {
                $id = (int) $c['id'];
                $c['score'] = array_sum($counts[$id] ?? []);
                if ($commentsReactions) {
                    $c['reaction_counts'] = $counts[$id] ?? [];
                    $c['reaction_actor'] = $mine[$id] ?? null;
                }
            }
            unset($c);
        }

        $commentTree = $commentsMode === 'flat' ? $approved : $this->comment->tree($approved);
        $orderedComments = CommentOrder::sort($commentTree, $commentsSort);
        if ($bestEnabled) {
            $orderedComments = self::pinBest($orderedComments);
        }
        $translations = $this->entryTranslations->translationsFor($post);

        $seoTitle = (string) (($post['seo_title'] ?? '') !== '' ? $post['seo_title'] : $postTitle);
        $description = (string) $hooks->applyFilters(
            Hooks::FILTER_SEO_DESCRIPTION,
            (string) (($post['seo_description'] ?? '') !== '' ? $post['seo_description'] : ($post['excerpt'] ?? '')),
            ['type' => 'post', 'post' => $post]
        );

        return [
            'title' => $seoTitle,
            'seo' => [
                'title' => $seoTitle,
                'description' => $description,
                // Обложка или первая картинка текста — чтобы превью в соцсетях было у записи.
                'image' => (string) (($post['cover_path'] ?? '') !== '' ? $post['cover_path'] : (EntryContent::firstContentImage($post['content_json'] ?? null) ?? '')),
                // Снятая галочка «в sitemap» или платный доступ убирают запись из индекса.
                'robots' => (int) ($post['in_sitemap'] ?? 1) === 1
                    && EntryAccess::normalizeVisibility((string) ($post['visibility'] ?? EntryAccess::PUBLIC)) === EntryAccess::PUBLIC
                    && !EntryAccess::requiresPurchase($post) ? null : 'noindex, follow',
                ...EntryTranslations::alternateSeo($post, $translations),
            ],
            'post' => $post,
            'author' => $author,
            'author_subscribed' => $authorSubscribed,
            'author_is_self' => $viewerId !== null && $viewerId === $authorId,
            'is_collective' => $isCollective,
            'author_donate_url' => $authorDonateUrl,
            'donate_mode' => DonationSettings::mode(),
            'post_title' => $postTitle,
            'language_links' => EntryTranslations::languageLinks($post, $translations),
            'content_html' => $content,
            'toc' => $renderer->headings($rawContent),
            'related' => $this->entryContent->decorate($this->entryQuery->related($postId, 3)),
            'tags' => $this->taxonomy->forPost($postId),
            'mentions' => $settings->flag('webmention.enabled') ? $this->webmention->approvedForPost($postId) : [],
            'comments' => $orderedComments,
            'comments_flat' => $commentsMode === 'flat',
            'comments_sort' => $commentsSort,
            'comments_can_reply' => $canReply,
            'comments_max_depth' => $settings->number('comments.max_depth', 1, 5),
            'comments_count' => count($approved),
            'comments_enabled' => $commentsEnabled,
            'comments_closed' => $commentsClosed,
            'comments_guests' => $commentsGuests,
            'comments_moderation' => $settings->flag('comments.moderation'),
            'comments_title_key' => EntryTypes::commentsTitleKey($postType),
            'comments_empty_key' => EntryTypes::commentsEmptyKey($postType),
            'comments_reply_key' => EntryTypes::commentsReplyKey($postType),
            'comments_submit_key' => EntryTypes::commentsSubmitKey($postType),
            'best_answer_enabled' => $bestEnabled,
            'reactions_enabled' => $reactionsEnabled,
            'reaction_mode' => $reactionMode,
            'reaction_kinds' => $reactionKinds,
            'comment_reaction_kinds' => $commentReactionKinds,
            'reaction_counts' => $reactionCounts,
            'reaction_actor' => $reactionActor,
            'comments_reactions' => $commentsReactions,
        ];
    }

    /**
     * Поднять выше ветки, содержащие лучший ответ (на каждом уровне).
     *
     * @param array<int, array<string, mixed>> $comments
     * @return array<int, array<string, mixed>>
     */
    private static function pinBest(array $comments): array
    {
        $best = [];
        $rest = [];
        foreach ($comments as $comment) {
            if (!empty($comment['children']) && is_array($comment['children'])) {
                $comment['children'] = self::pinBest($comment['children']);
            }
            if (self::branchHasBest($comment)) {
                $best[] = $comment;
            } else {
                $rest[] = $comment;
            }
        }

        return array_merge($best, $rest);
    }

    /**
     * @param array<string, mixed> $comment
     */
    private static function branchHasBest(array $comment): bool
    {
        if (!empty($comment['is_best'])) {
            return true;
        }
        foreach ((array) ($comment['children'] ?? []) as $child) {
            if (is_array($child) && self::branchHasBest($child)) {
                return true;
            }
        }

        return false;
    }
}
