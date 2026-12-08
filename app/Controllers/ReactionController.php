<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\PostQuery;
use App\Models\Reaction;
use App\Models\Settings;
use App\Services\Auth\AuthService;
use App\Services\Http\BinaryResponse;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Csrf;
use App\Services\Reactions\ActorKey;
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

        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            $this->fail('error.session_short', 403, $headers);
        }

        $type = trim((string) $this->request()->post('type')->asString());
        $targetId = $this->request()->post('target_id')->asPositiveInt();
        $kind = trim((string) $this->request()->post('kind')->asString());

        if (!in_array($type, Reaction::TYPES, true) || $targetId <= 0) {
            $this->fail('reaction.not_found', 404, $headers);
        }

        if (!self::enabledFor($type)) {
            $this->fail('reaction.disabled', 403, $headers);
        }

        if (!$this->targetExists($type, $targetId)) {
            $this->fail('reaction.not_found', 404, $headers);
        }

        $mode = Settings::value('reactions.mode') === 'reactions' ? 'reactions' : 'likes';
        $allowed = self::allowedKinds($mode);

        if ($mode === 'likes') {
            $kind = 'like';
        }
        if (!in_array($kind, $allowed, true)) {
            $kind = $allowed[0] ?? 'like';
        }

        $auth = new AuthService();
        $userId = $auth->check() ? $auth->id() : null;

        if ($userId === null) {
            if (!Settings::flag('reactions.guests')) {
                $this->fail('reaction.guests_only', 403, $headers);
            }
            if (!Throttle::attempt('reaction:' . Throttle::ip(), 60, 600)) {
                $this->fail('reaction.too_many', 429, $headers);
            }
        }

        $actorKey = ActorKey::forVisitor($userId);

        $result = Reaction::toggle($type, $targetId, $actorKey, $userId, $kind);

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
        return match ($type) {
            'post' => Settings::flag('reactions.posts'),
            'comment' => Settings::flag('reactions.comments'),
            default => false,
        };
    }

    /**
     * Разрешённые виды реакций для режима.
     *
     * @return array<int, string>
     */
    public static function allowedKinds(string $mode): array
    {
        if ($mode !== 'reactions') {
            return ['like'];
        }

        $configured = array_filter(array_map('trim', explode(',', Settings::value('reactions.kinds'))));
        $kinds = array_values(array_intersect(Reaction::KINDS, $configured));

        return $kinds === [] ? ['like'] : $kinds;
    }

    private function targetExists(string $type, int $targetId): bool
    {
        if ($type === 'post') {
            return PostQuery::findPublishedById($targetId) !== null;
        }

        $comment = Comment::find($targetId);

        return $comment !== null && (string) ($comment['status'] ?? '') === Comment::STATUS_APPROVED;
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
