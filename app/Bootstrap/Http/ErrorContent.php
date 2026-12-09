<?php

declare(strict_types=1);

namespace App\Bootstrap\Http;

use Hleb\Constructor\Attributes\Dependency;
use \App\Bootstrap\ContainerInterface;
use JsonException;

/**
 * Управление контентом возвращаемых HTTP-ошибок.
 *
 * Для обычных (HTML) запросов страница ошибки рендерится из темы
 * (`themes/default/errors/http.twig`; тема этот шаблон не переопределяет). Если по какой-то причине шаблонизатор
 * недоступен, отдаётся встроенный минимальный HTML (fallback), чтобы ошибка
 * никогда не превращалась в необработанное исключение.
 */
#[Dependency]
readonly final class ErrorContent
{
    /**
     * @param int $httpCode - код ошибки, например 404.
     * @param string $message - сообщение об ошибке, например 'Страница не найдена'.
     */
    public function __construct(
        private int                $httpCode,
        private string             $message,
        private ContainerInterface $container,
    )
    {
    }

    /**
     * Контент для метода GET (HTML-страница ошибки).
     *
     * @throws JsonException
     */
    public function get(): string
    {
        if ($this->container->request()->isAjax() || $this->container->request()->acceptsJson()) {
            return $this->other();
        }

        try {
            return $this->container->viewFinder()->render('errors/http', [
                'code' => $this->httpCode,
                'message' => $this->message,
            ]);
        } catch (\Throwable) {
            return $this->fallback();
        }
    }

    /**
     * Контент для 'POST', 'PUT', 'PATCH', 'DELETE'.
     *
     * AJAX и API получают JSON, обычная отправка формы — HTML-страницу ошибки.
     *
     * @throws JsonException
     */
    public function other(): string
    {
        if (!$this->container->request()->isAjax() && !$this->container->request()->acceptsJson()) {
            try {
                return $this->container->viewFinder()->render('errors/http', [
                    'code' => $this->httpCode,
                    'message' => $this->message,
                ]);
            } catch (\Throwable) {
                return $this->fallback();
            }
        }

        return (string) \json_encode([
            'error' => [
                'code' => $this->httpCode,
                'message' => $this->message,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Встроенная страница на случай недоступности шаблонизатора.
     */
    private function fallback(): string
    {
        $code = $this->httpCode;
        $message = htmlspecialchars($this->message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, noarchive">'
            . '<title>' . $code . '. ' . $message . '</title></head>'
            . '<body style="font-family:sans-serif;text-align:center;padding:12vh 20px;">'
            . '<div style="font-size:5rem;font-weight:700;color:#334155;line-height:1;">' . $code . '</div>'
            . '<div style="font-size:1.4rem;margin:.4em 0 1.2em;">' . $message . '</div>'
            . '<a href="/" style="color:#334155;">← ' . htmlspecialchars(\App\Services\I18n\TranslatorService::instance()->t('error.back_home'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>'
            . '</body></html>';
    }
}