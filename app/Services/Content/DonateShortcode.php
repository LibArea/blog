<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Payments\DonationSettings;
use App\Services\Payments\PaymentGateways;
use App\Services\Payments\PaymentService;

/**
 * Шорткод `[donate]` в тексте страницы: кнопка поддержки проекта.
 *
 * Регистрируется фильтром `shortcode.donate` (см. ControllerEvent).
 * Примеры:
 *   [donate]                        — поле суммы и кнопка
 *   [donate amount=300]             — кнопка на сумму 300 ₽
 *   [donate amount=300 label="Поддержать проект"]
 *
 * Если ни один платёжный шлюз не включён и не настроен, выводится заглушка,
 * а не видимый `[donate]`.
 */
final class DonateShortcode
{
    private const DEFAULT_AMOUNT_RUB = 300;

    /**
     * HTML-блок поддержки.
     *
     * @param array<string, string> $attrs
     * @param array<string, mixed> $context запись/страница, где встретился шорткод
     */
    public function render(array $attrs = [], array $context = []): string
    {
        if (!DonationSettings::enabled()) {
            return '';
        }

        $translator = TranslatorService::instance();

        if (PaymentGateways::default() === null) {
            return '<p class="note">' . $this->escape($translator->t('payment.error_gateway_unavailable')) . '</p>';
        }

        $label = trim((string) ($attrs['label'] ?? ''));
        if ($label === '') {
            $label = $translator->t('payment.support_button');
        }

        $amount = $this->parseAmountKopecks((string) ($attrs['amount'] ?? ''));

        $html = '<form class="donate-form" method="post" action="' . $this->escape(route('support.pay', [], 'post')) . '">';
        // Токен подставляет csrf.js из cookie: страница может прийти из кэша.
        $html .= '<input type="hidden" name="csrf" value="" data-csrf="cookie">';
        $html .= '<input type="hidden" name="back" value="' . $this->escape($this->backPath($context)) . '">';

        if ($amount > 0) {
            $html .= '<input type="hidden" name="amount" value="' . intdiv($amount, 100) . '">';
        } else {
            $html .= '<label class="note">' . $this->escape($translator->t('payment.support_amount_label')) . ' '
                . '<input class="donate-form__input" type="number" name="amount" min="1" step="1" value="'
                . self::DEFAULT_AMOUNT_RUB . '" required></label> ';
        }

        $html .= '<button type="submit" class="btn btn--primary">' . $this->escape($label) . '</button>';
        $html .= '</form>';

        return $this->errorHtml() . $html;
    }

    /** Сообщение об ошибке возврата из pay(), переданное в query-параметре support_error. */
    private function errorHtml(): string
    {
        $code = trim((string) ($_GET['support_error'] ?? ''));
        if ($code === '') {
            return '';
        }

        $allowed = ['amount_invalid', 'rate_limited', 'gateway_unavailable', 'gateway_failed', 'donations_disabled'];
        $key = in_array($code, $allowed, true) ? 'payment.error_' . $code : 'payment.error_generic';
        $text = TranslatorService::instance()->t($key);

        return '<p class="donate-form__error">' . $this->escape($text) . '</p>';
    }

    /** Сумма в копейках из атрибута `amount` (в рублях). 0 — не задана или вне диапазона. */
    private function parseAmountKopecks(string $raw): int
    {
        $value = trim($raw);
        if ($value === '' || !ctype_digit($value)) {
            return 0;
        }

        $kopecks = (int) $value * 100;
        if ($kopecks < PaymentService::MIN_AMOUNT || $kopecks > PaymentService::MAX_AMOUNT) {
            return 0;
        }

        return $kopecks;
    }

    /** @param array<string, mixed> $context */
    private function backPath(array $context): string
    {
        $slug = trim((string) ($context['slug'] ?? ''));
        if ($slug !== '') {
            $locale = trim((string) ($context['locale'] ?? ''));
            $path = Url::post($slug, $locale !== '' ? $locale : null);
            if (str_starts_with($path, '/') && !str_starts_with($path, '//') && !str_contains($path, '\\')) {
                return $path;
            }
        }

        return '/';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
