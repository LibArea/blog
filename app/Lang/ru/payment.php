<?php

declare(strict_types=1);

return [
    'payment.order_title' => 'Заказ №{id}',
    'payment.status_paid' => 'Оплата получена, доступ открыт.',
    'payment.status_pending' => 'Ожидаем подтверждение оплаты.',
    'payment.pending_hint' => 'Если вы уже оплатили, обновите страницу через несколько секунд.',
    'payment.refresh' => 'Проверить оплату',
    'payment.open_post' => 'Открыть материал',
    'payment.back_to_post' => 'Вернуться к записи',
    'payment.status_refunded' => 'Платёж возвращён.',
    'payment.status_cancelled' => 'Заказ отменён.',
    'payment.error_auth_required' => 'Войдите, чтобы оформить доступ.',
    'payment.error_post_not_found' => 'Запись не найдена или недоступна для покупки.',
    'payment.error_not_paid' => 'Эта запись не продаётся.',
    'payment.error_amount_invalid' => 'Некорректная сумма оплаты.',
    'payment.error_already_available' => 'У вас уже есть доступ к этой записи.',
    'payment.error_already_purchased' => 'Вы уже покупали эту запись.',
    'payment.error_gateway_unavailable' => 'Онлайн-оплата временно недоступна.',
    'payment.error_gateway_failed' => 'Не удалось создать платёж. Попробуйте позже.',
    'payment.error_rate_limited' => 'Слишком много попыток. Попробуйте позже.',
    'payment.error_csrf' => 'Сессия истекла. Обновите страницу и попробуйте снова.',
    'payment.error_invalid_provider' => 'Платёжный шлюз настроен некорректно.',
    'payment.error_invalid_payment_id' => 'Шлюз вернул некорректный номер платежа.',
    'payment.error_order_not_found' => 'Заказ не найден.',
    'payment.error_order_not_pending' => 'Заказ уже не ожидает оплаты.',
    'payment.error_duplicate_payment' => 'Этот платёж уже зарегистрирован.',
    'payment.error_generic' => 'Не удалось начать оплату. Попробуйте позже.',
];
