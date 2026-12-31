<?php

declare(strict_types=1);

namespace App\Services\Themes;

use App\Bootstrap\Env;
use App\Services\Plugins\PluginManager;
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

    public function __construct(
        ThemeManager $themes,
        PluginManager $plugins,
        MyBlogTwigExtension $extension,
    ) {
        $active = $themes->active();
        $default = $themes->path('default');

        // Цепочка наследования: тема → родитель → … → базовая.
        $paths = [];
        foreach ($themes->chain($active) as $slug) {
            $paths[] = $themes->path($slug);
        }
        if ($paths === [] && is_dir($default)) {
            $paths[] = $default;
        }

        // Путь ресурсов добавляется только если папка существует
        // (Twig падает на несуществующем пути загрузчика).
        $resourcesViews = dirname(__DIR__, 3) . '/resources/views';
        if (is_dir($resourcesViews)) {
            $paths[] = $resourcesViews;
        }

        // Основной набор путей: активная тема, затем базовая.
        $themed = new FilesystemLoader($paths);

        // Служебные шаблоны (админка, вход, ошибки) всегда из базовой темы.
        $basePaths = is_dir($default) ? [$default] : [];
        if (is_dir($resourcesViews)) {
            $basePaths[] = $resourcesViews;
        }
        $base = new FilesystemLoader($basePaths);

        // Шаблоны плагинов: каждый плагин — свой namespace `@plugin-{slug}`,
        // чтобы плагин мог отдать свою форму настроек, не трогая тему.
        // Разметка живёт в `<плагин>/templates/`; плагины, где её там нет,
        // подключаются корнем — как было до появления папки.
        foreach ($plugins->all() as $slug => $manifest) {
            $dir = (string) ($manifest['dir'] ?? '');
            if ($dir === '' || !is_dir($dir)) {
                continue;
            }

            $templates = $dir . '/templates';
            $root = is_dir($templates) ? $templates : $dir;

            $themed->addPath($root, 'plugin-' . $slug);
            $base->addPath($root, 'plugin-' . $slug);
        }

        // Общие партиалы тем: доступны через namespace @shared.
        $sharedDir = dirname(__DIR__, 3) . '/themes/_shared';
        if (is_dir($sharedDir)) {
            $themed->addPath($sharedDir, 'shared');
            $base->addPath($sharedDir, 'shared');
        }

        $loader = new ThemeLoader($themed, $base);

        // Кэш компилированных шаблонов — storage/cache/twig
        $cacheDir = dirname(__DIR__, 3) . '/storage/cache/twig';

        $debug = Env::debug();

        $this->twig = new Environment($loader, [
            'cache' => is_dir($cacheDir) || @mkdir($cacheDir, 0755, true) ? $cacheDir : false,
            // В production шаблоны не проверяются на изменения: каждый рендер
            // иначе делает filemtime по всей цепочке шаблонов.
            'auto_reload' => $debug,
            // Строгий режим везде. С опечаткой в имени переменной шаблон молча
            // выводил пустое место, и такая страница попадала в кэш целиком:
            // ошибку замечали только по жалобе читателя. При включённом
            // auto_reload рестарт после правки шаблона не нужен в любом режиме.
            'strict_variables' => true,
        ]);

        // Глобальные функции тем: setting(), config(), app_name(), asset(), auth...
        $this->twig->addExtension($extension);
    }

    /**
     * Отрендерить шаблон темы/ресурсов.
     *
     * @param string $template имя шаблона относительно корня темы, например 'index'
     * @param array<string, mixed> $params переменные шаблона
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
