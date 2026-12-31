<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Reaction;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Hooks\Hooks;
use App\Services\Http\BinaryResponse;
use App\Services\I18n\TranslatorService;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;

/**
 * Реакции на посты и комментарии: лайк или эмодзи-реакция.
 */
final class ReactionController extends Controller
{
    /** Переключить реакцию (POST, JSON). */
    public function toggle(): void
    {
        $headers = ['Cache-Control' => 'no-store'];


        $type = trim((string) $this->request()->post('type')->asString());
        $targetId = $this->request()->post('target_id')->asPositiveInt();
        $kind = trim((string) $this->request()->post('kind')->asString());

        if (!in_array($type, Reaction::TYPES, true) || $targetId <= 0) {
            $this->fail('reaction.not_found', 404, $headers);
        }

        $type = Reaction::normalizeType($type);

        if (!self::enabledFor($type)) {
            $this->fail('reaction.disabled', 403, $headers);
        }

        $auth = $this->container->auth();
        $userId = $auth->check() ? $auth->id() : null;
        $viewer = $auth->check() ? $auth->user() : null;

        if (!$this->targetExists($type, $targetId, $viewer)) {
            $this->fail('reaction.not_found', 404, $headers);
        }

        $mode = ReactionSettings::mode($type);
        $allowed = $this->allowedKinds($mode);

        if ($mode === 'likes') {
            $kind = 'like';
        }
        if (!in_array($kind, $allowed, true)) {
            $kind = $allowed[0] ?? 'like';
        }

        if ($userId === null) {
            if (!$this->container->typedSettings()->flag('reactions.guests')) {
                $this->fail('reaction.guests_only', 403, $headers);
            }
            if (!$this->container->throttle()->attempt('reaction:' . Throttle::ip(), 60, 600)) {
                $this->fail('reaction.too_many', 429, $headers);
            }
        }

        $actorKey = ActorKey::forVisitor($userId);

        $result = $this->container->reaction()->toggle($type, $targetId, $actorKey, $userId, $kind);

        $this->container->hooks()->doAction(
            Hooks::REACTION_TOGGLED,
            $type,
            $targetId,
            $result['kind'],
            $result['active'],
            $userId,
            $actorKey,
            $result['action'],
            $result['previous_kind']
        );

        $this->invalidatePostCache($type, $targetId);

        BinaryResponse::send(
            (string) json_encode([
                'ok' => true,
                'active' => $result['active'],
                'kind' => $result['kind'],
                'counts' => $result['counts'],
            ], JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            $headers
        );
    }

    /** Включены ли реакции для цели. */
    public static function enabledFor(string $type): bool
    {
        return in_array($type, Reaction::TYPES, true) && ReactionSettings::enabled(Reaction::normalizeType($type));
    }

    /**
     * Разрешённые виды реакций для режима.
     *
     * @return array<int, string>
     */
    private function allowedKinds(string $mode): array
    {
        return ReactionSettings::kindsForMode($mode, $this->container->typedSettings()->string('reactions.kinds', 'like'));
    }

    /**
     * Реакция меняет счётчики на странице поста и в списках — сбрасываем только их.
     */
    private function invalidatePostCache(string $type, int $targetId): void
    {
        $postId = $targetId;

        if ($type === 'comment') {
            $comment = $this->container->comment()->find($targetId);
            $postId = (int) ($comment['entry_id'] ?? 0);
        }

        PageCache::forgetTags(CacheInvalidator::forReaction($postId > 0 ? $postId : null));
    }

    /** @param array<string, mixed>|null $viewer */
    private function targetExists(string $type, int $targetId, ?array $viewer): bool
    {
        if ($type === 'entry') {
            $post = $this->container->entryQuery()->findPublishedAnyVisibilityById($targetId);

            return $post !== null && $this->container->entryAccess()->canView($post, $viewer);
        }

        $comment = $this->container->comment()->find($targetId);
        if ($comment === null
            || (string) ($comment['status'] ?? '') !== Comment::STATUS_APPROVED
            || !empty($comment['deleted_at'])
        ) {
            return false;
        }

        $post = $this->container->entryQuery()->findPublishedAnyVisibilityById((int) ($comment['entry_id'] ?? 0), null);

        return $post !== null && $this->container->entryAccess()->canView($post, $viewer);
    }

    /**
     * @param array<string, string> $headers
     */
    private function fail(string $messageKey, int $status, array $headers): never
    {
        if (!headers_sent()) {
            http_response_code($status);
        }

        BinaryResponse::send(
            (string) json_encode([
                'ok' => false,
                'error' => TranslatorService::instance()->t($messageKey),
            ], JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            $headers
        );
    }
}
