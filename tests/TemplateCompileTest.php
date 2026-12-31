<?php

declare(strict_types=1);

use App\Services\Themes\MyBlogTwigExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require_once __DIR__ . '/Support/TwigExtensionFactory.php';

/**
 * Каждый шаблон темы должен компилироваться: опечатка в теге или обращение
 * к незарегистрированной функции ловятся до выкладки.
 */
final class TemplateCompileTest extends TestCase
{
    /** @return array<int, string> */
    private function themeDirectories(): array
    {
        $root = dirname(__DIR__) . '/themes';
        $dirs = [];

        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_file($dir . '/theme.json')) {
                $dirs[] = $dir;
            }
        }

        return $dirs;
    }

    /** @return array<int, string> */
    private function templateNames(string $directory): array
    {
        $names = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'twig') {
                $names[] = str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1));
            }
        }

        sort($names);

        return $names;
    }

    public function testEveryThemeTemplateCompiles(): void
    {
        $failures = [];
        $themes = $this->themeDirectories();
        $this->assertNotSame([], $themes, 'Не найдено ни одной темы');

        foreach ($themes as $themeDir) {
            $loader = new FilesystemLoader([$themeDir, dirname(__DIR__) . '/themes/default']);
            $twig = new Environment($loader, ['cache' => false, 'strict_variables' => true, 'autoescape' => 'html']);
            $twig->addExtension(TwigExtensionFactory::make());

            foreach ($this->templateNames($themeDir) as $name) {
                try {
                    $twig->load($name);
                } catch (\Throwable $e) {
                    $failures[] = basename($themeDir) . '/' . $name . ': ' . $e->getMessage();
                }
            }
        }

        $this->assertSame([], $failures, "Ошибки в шаблонах:\n" . implode("\n", $failures));
    }
}
