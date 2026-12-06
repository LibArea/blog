<?php

declare(strict_types=1);

namespace App\Services\Themes;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Рендер шаблонов тем через Twig c fallback-цепочкой:
 *
 *   1. themes/{active}/...   — переопределение в активной теме
 *   2. themes/default/...    — базовая тема (там же лежит админка)
 *   3. resources/views/...   — шаблоны приложения, если папка есть
 *
 * Тема может переопределять только нужные шаблоны: остальные (админка,
 * формы входа, страницы ошибок) берутся из базовой темы.
 */
final class ViewFinder
{
    private Environment $twig;

    public function __construct(private readonly ThemeManager $themes)
    {
        $active = $themes->active();
        $default = $themes->path('default');

        // Активная тема — основной источник; базовая тема — fallback.
        $paths = [$themes->path($active)];
        if ($active !== 'default' && is_dir($default)) {
            $paths[] = $default;
        }

        // Путь ресурсов добавляется только если папка существует
        // (Twig падает на несуществующем пути загрузчика).
        $resourcesViews = dirname(__DIR__, 3) . '/resources/views';
        if (is_dir($resourcesViews)) {
            $paths[] = $resourcesViews;
        }

        $loader = new FilesystemLoader($paths);

        // Кэш компилированных шаблонов — storage/cache/twig
        $cacheDir = dirname(__DIR__, 3) . '/storage/cache/twig';

        $this->twig = new Environment($loader, [
            'cache' => is_dir($cacheDir) || @mkdir($cacheDir, 0755, true) ? $cacheDir : false,
            'auto_reload' => true, // при разработке всегда перекомпиляция
            'strict_variables' => false,
        ]);

        // Глобальные функции тем: setting(), config(), app_name(), asset(), auth...
        $this->twig->addExtension(new MyBlogTwigExtension());
    }

    /**
     * Отрендерить шаблон темы/ресурсов.
     *
     * @param string $template имя шаблона относительно корня темы, например 'index'
     * @param array  $params   переменные шаблона
     */
    public function render(string $template, array $params = []): string
    {
        return $this->twig->render($template . '.twig', $params);
    }

    public function twig(): Environment
    {
        return $this->twig;
    }
}