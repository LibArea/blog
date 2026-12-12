<?php

declare(strict_types=1);

namespace App\Services\Comments;

/**
 * Кому не нужно отправлять письма о комментариях.
 *
 * Вынесено отдельно, чтобы правило проверялось тестами без базы и почты:
 * сервис комментариев решает, что делать, а «кто есть кто» — здесь.
 */
final class NotificationRules
{
    /**
     * Комментарий написал сам получатель уведомления.
     *
     * Совпадения адреса достаточно для гостя — у него нет учётной записи.
     * Для зарегистрированного проверяем ещё и id: человек может писать
     * с другого адреса, но письмо о своём же комментарии ему не нужно.
     */
    public static function isOwnComment(
        string $authorEmail,
        ?int $authorId,
        string $recipientEmail,
        ?int $recipientId,
    ): bool {
        $authorEmail = trim($authorEmail);
        $recipientEmail = trim($recipientEmail);

        if ($authorEmail !== '' && $recipientEmail !== '' && strcasecmp($authorEmail, $recipientEmail) === 0) {
            return true;
        }

        return $authorId !== null && $recipientId !== null && $authorId === $recipientId;
    }
}
