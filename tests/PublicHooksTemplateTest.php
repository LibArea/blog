<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Публичные хуки должны быть подключены во всех темах, а не только в default.
 */
final class PublicHooksTemplateTest extends TestCase
{
    /**
     * Темы, где навигация собрана вручную и `menu_items()` в раскладке нет.
     *
     * `habra` выводит в боковом блоке фиксированный набор ссылок (первая
     * страница, категории, архив), поэтому требование про хук nav.items к ней
     * не применяется — остальные хуки проверяются как обычно.
     */
    private const MANUAL_NAV = ['habra'];

    public function testLayoutsHaveHeaderFooterAndMenuHooks(): void
    {
        $root = dirname(__DIR__) . '/themes';
        foreach (['default', 'habra', 'journal', 'minimal', 'notebook'] as $theme) {
            $html = (string) file_get_contents($root . '/' . $theme . '/layout.twig');

            foreach (['header.start', 'header.actions', 'header.end', 'footer.links'] as $hook) {
                $this->assertStringContainsString("do_action('" . $hook . "')", $html, $theme . ': ' . $hook);
            }

            if (in_array($theme, self::MANUAL_NAV, true)) {
                continue;
            }

            $this->assertStringContainsString('menu_items()', $html, $theme . ': nav.items');
        }
    }

    public function testLayoutsSharePageShellContract(): void
    {
        $root = dirname(__DIR__) . '/themes';
        foreach (['default', 'habra', 'journal', 'minimal', 'notebook'] as $theme) {
            $html = (string) file_get_contents($root . '/' . $theme . '/layout.twig');

            $this->assertStringContainsString('page-shell', $html, $theme . ': page-shell');
            $this->assertStringContainsString('page-shell--wide', $html, $theme . ': wide_content');
            $this->assertStringContainsString('page-shell--single', $html, $theme . ': hide_sidebar');
            $this->assertStringContainsString('wide_content', $html, $theme . ': wide_content variable');
        }
    }

    public function testListingAndAuthPagesUseSharedPageHead(): void
    {
        $root = dirname(__DIR__);
        $partial = $root . '/themes/default/blog/parts/page-head.twig';
        $this->assertFileExists($partial);
        $this->assertStringContainsString('class="head"', (string) file_get_contents($partial));
        $this->assertStringContainsString('class="head__text"', (string) file_get_contents($partial));
        $this->assertStringContainsString('class="title"', (string) file_get_contents($partial));

        foreach (['default', 'habra', 'journal', 'minimal', 'notebook'] as $theme) {
            foreach (['archive', 'categories', 'search', 'tag'] as $page) {
                $file = $root . '/themes/' . $theme . '/blog/' . $page . '.twig';
                $this->assertFileExists($file);
                $this->assertStringContainsString(
                    "blog/parts/page-head.twig",
                    $this->templateSource($file),
                    $theme . '/blog/' . $page
                );
            }
        }

        foreach (['login', 'register', 'forgot', 'reset', 'two-factor', 'access'] as $auth) {
            $file = $root . '/themes/default/auth/' . $auth . '.twig';
            $this->assertStringContainsString(
                "blog/parts/page-head.twig",
                (string) file_get_contents($file),
                'auth/' . $auth
            );
        }
    }

    public function testCardsAndListingHeadersHaveHooksInEveryTheme(): void
    {
        $root = dirname(__DIR__) . '/themes';

        $cards = [
            'default' => ['blog/parts/post-card.twig', 'blog/parts/list.twig'],
            'habra' => ['blog/parts/post-card.twig', 'blog/parts/list.twig'],
            'journal' => ['index.twig', 'blog/parts/post-card.twig'],
            'medium' => ['blog/parts/post-card.twig'],
            'minimal' => ['blog/parts/post-card.twig'],
            'notebook' => ['blog/parts/entry.twig'],
        ];
        foreach ($cards as $theme => $files) {
            foreach ($files as $file) {
                $html = $this->templateSource($root . '/' . $theme . '/' . $file);
                $this->assertStringContainsString("do_action('entry.card.before',", $html, $theme . '/' . $file);
                $this->assertStringContainsString("do_action('entry.card.after',", $html, $theme . '/' . $file);
            }
        }

        $listingPages = ['category.twig', 'tag.twig', 'archive.twig', 'search.twig', 'categories.twig'];
        foreach (['default', 'habra', 'journal', 'minimal', 'notebook'] as $theme) {
            foreach ($listingPages as $file) {
                $html = $this->templateSource($root . '/' . $theme . '/blog/' . $file);
                $this->assertStringContainsString("do_action('listing.header.before',", $html, $theme . '/' . $file);
                $this->assertStringContainsString("do_action('listing.header.after',", $html, $theme . '/' . $file);
            }

            $html = $this->templateSource($root . '/' . $theme . '/index.twig');
            $this->assertStringContainsString("do_action('listing.header.before',", $html, $theme . '/index.twig');
            $this->assertStringContainsString("do_action('listing.header.after',", $html, $theme . '/index.twig');
        }

        foreach (['default', 'habra', 'minimal', 'notebook'] as $theme) {
            $html = $this->templateSource($root . '/' . $theme . '/blog/author.twig');
            $this->assertStringContainsString("do_action('listing.header.before',", $html, $theme . '/blog/author.twig');
            $this->assertStringContainsString("do_action('listing.header.after',", $html, $theme . '/blog/author.twig');
            $this->assertStringContainsString("do_action('author.profile.card',", $html, $theme . '/blog/author.twig');
        }
    }

    /** Содержимое шаблона вместе с подключёнными @shared-секциями. */
    private function templateSource(string $file): string
    {
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        if (preg_match_all('/@shared\/([A-Za-z0-9_.\/-]+\.twig)/', $content, $matches) > 0) {
            $sharedRoot = dirname(__DIR__) . '/themes/_shared/';
            foreach ($matches[1] as $relative) {
                $shared = $sharedRoot . $relative;
                if (is_file($shared)) {
                    $content .= "\n" . (string) file_get_contents($shared);
                }
            }
        }

        return $content;
    }
}
