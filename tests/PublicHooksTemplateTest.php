<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Публичные хуки должны быть подключены во всех темах, а не только в default.
 */
final class PublicHooksTemplateTest extends TestCase
{
    public function testLayoutsHaveHeaderFooterAndMenuHooks(): void
    {
        $root = dirname(__DIR__) . '/themes';
        foreach (['default', 'habra', 'journal', 'minimal', 'notebook'] as $theme) {
            $html = (string) file_get_contents($root . '/' . $theme . '/layout.twig');

            foreach (['header.start', 'header.actions', 'header.end', 'footer.links'] as $hook) {
                $this->assertStringContainsString("do_action('" . $hook . "')", $html, $theme . ': ' . $hook);
            }
            $this->assertStringContainsString('menu_items()', $html, $theme . ': nav.items');
        }
    }

    public function testCardsAndListingHeadersHaveHooksInEveryTheme(): void
    {
        $root = dirname(__DIR__) . '/themes';

        $cards = [
            'default' => ['index.twig', 'blog/parts/list.twig'],
            'habra' => ['index.twig', 'blog/parts/list.twig'],
            'journal' => ['index.twig', 'blog/parts/cards.twig'],
            'minimal' => ['blog/parts/postlist.twig'],
            'notebook' => ['blog/parts/entry.twig'],
        ];
        foreach ($cards as $theme => $files) {
            foreach ($files as $file) {
                $html = (string) file_get_contents($root . '/' . $theme . '/' . $file);
                $this->assertStringContainsString("do_action('post.card.before',", $html, $theme . '/' . $file);
                $this->assertStringContainsString("do_action('post.card.after',", $html, $theme . '/' . $file);
            }
        }

        $listingPages = ['category.twig', 'tag.twig', 'archive.twig', 'search.twig', 'categories.twig'];
        foreach (['default', 'habra', 'journal', 'minimal', 'notebook'] as $theme) {
            foreach ($listingPages as $file) {
                $html = (string) file_get_contents($root . '/' . $theme . '/blog/' . $file);
                $this->assertStringContainsString("do_action('listing.header.before',", $html, $theme . '/' . $file);
                $this->assertStringContainsString("do_action('listing.header.after',", $html, $theme . '/' . $file);
            }

            $html = (string) file_get_contents($root . '/' . $theme . '/index.twig');
            $this->assertStringContainsString("do_action('listing.header.before',", $html, $theme . '/index.twig');
            $this->assertStringContainsString("do_action('listing.header.after',", $html, $theme . '/index.twig');
        }

        foreach (['default', 'habra', 'minimal', 'notebook'] as $theme) {
            $html = (string) file_get_contents($root . '/' . $theme . '/blog/author.twig');
            $this->assertStringContainsString("do_action('listing.header.before',", $html, $theme . '/blog/author.twig');
            $this->assertStringContainsString("do_action('listing.header.after',", $html, $theme . '/blog/author.twig');
            $this->assertStringContainsString("do_action('author.profile.card',", $html, $theme . '/blog/author.twig');
        }
    }
}
