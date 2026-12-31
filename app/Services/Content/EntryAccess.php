<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Contracts\Session;
use App\Models\AccessGrant;
use App\Models\EntryAuthor;
use App\Services\Security\ContentPolicy;
use App\Services\Settings\BlogMode;

/**
 * Доступ к записи с учётом видимости: public, unlisted, members, private, password.
 */
final class EntryAccess
{
    public function __construct(
        private readonly Session $session,
        private readonly AccessGrant $accessGrant,
        private readonly EntryAuthor $entryAuthor,
        private readonly ContentPolicy $contentPolicy,
    ) {
    }

    public const PUBLIC = 'public';

    public const UNLISTED = 'unlisted';

    public const MEMBERS = 'members';

    public const PRIVATE = 'private';

    public const PASSWORD = 'password';

    /** @var list<string> */
    public const VISIBILITIES = [
        self::PUBLIC,
        self::UNLISTED,
        self::MEMBERS,
        self::PRIVATE,
        self::PASSWORD,
    ];

    /** @var list<string> */
    public const CURRENCIES = ['RUB', 'USD', 'EUR'];

    /** Минимальная цена платной записи — 1 рубль в копейках. */
    public const MIN_PRICE = 100;

    /** Максимальная цена записи — 1 000 000 рублей в копейках. */
    public const MAX_PRICE = 100000000;

    public static function normalizeVisibility(string $visibility): string
    {
        $visibility = trim($visibility);

        return in_array($visibility, self::VISIBILITIES, true) ? $visibility : self::PUBLIC;
    }

    public static function normalizeCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        return in_array($currency, self::CURRENCIES, true) ? $currency : 'RUB';
    }

    /** @param array<string, mixed> $post */
    public static function price(array $post): int
    {
        return max(0, (int) ($post['price'] ?? 0));
    }

    /** @param array<string, mixed> $post */
    public static function currency(array $post): string
    {
        return self::normalizeCurrency((string) ($post['currency'] ?? 'RUB'));
    }

    /**
     * Запись продаётся за отдельную плату.
     *
     * @param array<string, mixed> $post
     */
    public static function requiresPurchase(array $post): bool
    {
        return self::price($post) > 0 && BlogMode::paidPostsEnabled();
    }

    /**
     * Разобрать цену из формы (рубли с копейками) в копейки.
     * Пустая строка — бесплатная запись (0), некорректное значение — null.
     */
    public static function parsePriceInput(string $input): ?int
    {
        $input = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($input));
        if ($input === '') {
            return 0;
        }
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $input)) {
            return null;
        }

        [$whole, $fraction] = array_pad(explode('.', $input, 2), 2, '');
        if (strlen($whole) > 10) {
            return null;
        }

        $value = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        if ($value > self::MAX_PRICE) {
            return null;
        }

        return $value;
    }

    /**
     * Доступ к странице по видимости, без учёта платного доступа.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public function canSeePage(array $post, ?array $user): bool
    {
        $visibility = self::normalizeVisibility((string) ($post['visibility'] ?? self::PUBLIC));

        if ($visibility === self::PUBLIC || $visibility === self::UNLISTED) {
            return true;
        }

        if ($visibility === self::MEMBERS) {
            return $user !== null && (int) ($user['id'] ?? 0) > 0;
        }

        if ($visibility === self::PRIVATE) {
            return $user !== null && $this->canManage($post, $user);
        }

        if ($visibility === self::PASSWORD) {
            if ($user !== null && $this->canManage($post, $user)) {
                return true;
            }

            $hash = (string) ($post['password_hash'] ?? '');
            $id = (int) ($post['id'] ?? 0);
            $stored = $this->session->get('post_unlock_' . $id);

            return $id > 0 && $hash !== '' && is_string($stored)
                && hash_equals(self::token($hash), $stored);
        }

        return false;
    }

    /**
     * Можно ли посетителю читать полный текст записи.
     *
     * Учитывает видимость и отдельную оплату: купленный доступ хранится
     * в access_grants, автор/соавтор/управляющий видят запись без покупки.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public function canView(array $post, ?array $user): bool
    {
        if (!$this->canSeePage($post, $user)) {
            return false;
        }

        if (!self::requiresPurchase($post)) {
            return true;
        }

        if ($user !== null && $this->canManage($post, $user)) {
            return true;
        }

        return $this->hasPurchase($post, $user);
    }

    /**
     * Есть ли у пользователя действующий доступ к платной записи.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public function hasPurchase(array $post, ?array $user): bool
    {
        $userId = $user !== null ? (int) ($user['id'] ?? 0) : 0;
        $postId = (int) ($post['id'] ?? 0);

        if ($userId < 1 || $postId < 1 || !self::requiresPurchase($post)) {
            return false;
        }

        return $this->accessGrant->hasActive($userId, AccessGrant::RESOURCE_POST, $postId);
    }

    /** @param array<string, mixed> $post */
    public static function needsPassword(array $post): bool
    {
        return self::normalizeVisibility((string) ($post['visibility'] ?? self::PUBLIC)) === self::PASSWORD
            && (string) ($post['password_hash'] ?? '') !== '';
    }

    /** @param array<string, mixed> $post */
    public static function verifyPassword(array $post, string $password): bool
    {
        $hash = (string) ($post['password_hash'] ?? '');

        return $hash !== '' && $password !== '' && password_verify($password, $hash);
    }

    /** @param array<string, mixed> $post */
    public function unlock(array $post): void
    {
        $id = (int) ($post['id'] ?? 0);
        $hash = (string) ($post['password_hash'] ?? '');
        if ($id > 0 && $hash !== '') {
            $this->session->set('post_unlock_' . $id, self::token($hash));
        }
    }

    public function lock(int $postId): void
    {
        if ($postId > 0) {
            $this->session->set('post_unlock_' . $postId, null);
        }
    }

    /**
     * Автор, соавтор или носитель права типа.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $user
     */
    public function canManage(array $post, array $user): bool
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return false;
        }

        if ((int) ($post['author_id'] ?? 0) === $userId) {
            return true;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId > 0 && $this->entryAuthor->isCoAuthor($postId, $userId)) {
            return true;
        }

        $type = (string) ($post['type'] ?? 'post');

        return $this->contentPolicy->canManageTypeOrEditContent($type, $userId, $user);
    }

    private static function token(string $hash): string
    {
        return hash('sha256', $hash);
    }
}
