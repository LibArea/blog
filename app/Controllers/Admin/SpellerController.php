<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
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
