<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Установочный файл не поставляется, а предупреждение о нём видит только администратор.
 */
final class AdminInstallWarningTest extends TestCase
{
    public function testWebInstallerIsNotShipped(): void
    {
        $root = dirname(__DIR__);
        $this->assertFileDoesNotExist($root . '/public/install.php');

        $index = (string) file_get_contents($root . '/public/index.php');
        $this->assertStringNotContainsString("Location: /install.php", $index);
        $this->assertStringContainsString('bin/install.php', $index);
        $this->assertStringContainsString('http_response_code(503)', $index);
    }

    public function testInstallFileBannerRequiresSystemManage(): void
    {
        $root = dirname(__DIR__);

        $layout = (string) file_get_contents($root . '/themes/default/admin/layout.twig');
        $this->assertStringContainsString("{% if install_file_exists() and auth.can('system.manage') %}", $layout);

        $robots = (string) file_get_contents($root . '/app/Controllers/SeoController.php');
        $this->assertStringNotContainsString('/install.php', $robots);
    }
}
