<?php

declare(strict_types=1);

use App\Services\Themes\ThemeTemplatePolicy;
use PHPUnit\Framework\TestCase;

final class ThemeTemplatePolicyTest extends TestCase
{
    public function testAdminTemplatesAreProtected(): void
    {
        $this->assertTrue(ThemeTemplatePolicy::isProtected('admin/layout.twig'));
        $this->assertTrue(ThemeTemplatePolicy::isProtected('admin/entries/index.twig'));
        $this->assertTrue(ThemeTemplatePolicy::isProtected('/admin/layout.twig'));
    }

    public function testAuthAndErrorTemplatesAreProtected(): void
    {
        $this->assertTrue(ThemeTemplatePolicy::isProtected('auth/login.twig'));
        $this->assertTrue(ThemeTemplatePolicy::isProtected('auth/layout.twig'));
        $this->assertTrue(ThemeTemplatePolicy::isProtected('errors/http.twig'));
        $this->assertTrue(ThemeTemplatePolicy::isProtected('maintenance.twig'));
        $this->assertTrue(ThemeTemplatePolicy::isProtected('maintenance'));
    }

    public function testPublicTemplatesStayOpenForTheme(): void
    {
        $this->assertFalse(ThemeTemplatePolicy::isProtected('layout.twig'));
        $this->assertFalse(ThemeTemplatePolicy::isProtected('index.twig'));
        $this->assertFalse(ThemeTemplatePolicy::isProtected('blog/post.twig'));
        $this->assertFalse(ThemeTemplatePolicy::isProtected('blog/parts/comment-actions.twig'));
    }

    public function testSimilarNamesAreNotProtected(): void
    {
        $this->assertFalse(ThemeTemplatePolicy::isProtected('administrator/index.twig'));
        $this->assertFalse(ThemeTemplatePolicy::isProtected('authors/list.twig'));
        $this->assertFalse(ThemeTemplatePolicy::isProtected('blog/maintenance-note.twig'));
    }

    public function testPluginTemplatesAreOpen(): void
    {
        $this->assertFalse(ThemeTemplatePolicy::isProtected('@plugin-seo/settings.twig'));
    }
}
