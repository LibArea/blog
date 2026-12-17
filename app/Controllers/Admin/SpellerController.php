<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Security\Csrf;
use App\Services\Seo\YandexSpeller;
use Hleb\Base\Controller;

/**
 * AJAX-проверка орфографии для редактора записей через Яндекс.Спеллер.
 */
final class SpellerController extends Controller
{
    use AdminHelpers;

    public function check(): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            return $this->json(['ok' => false, 'error' => $this->t('error.session_expired')]);
        }

        $text = trim((string) $this->request()->post('text')->value());
        $result = YandexSpeller::check($text);

        if (!$result['ok']) {
            return $this->json(['ok' => false, 'error' => $result['error']]);
        }

        return $this->json([
            'ok' => true,
            'errors' => $result['errors'],
            'count' => count($result['errors']),
        ]);
    }
}
