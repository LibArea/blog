<?php

declare(strict_types=1);

use App\Models\Entry;
use App\Services\Export\ContentExport;
use App\Services\System\Version;
use PHPUnit\Framework\TestCase;

/**
 * Экспорт контента: секреты не должны попадать в архив, версия читается
 * из файла, метка схемы форматируется в дату.
 */
final class ContentExportTest extends TestCase
{
    public function testSecretSettingsAreRecognised(): void
    {
        $this->assertTrue(ContentExport::isSecretSetting('captcha.recaptcha_secret'));
        $this->assertTrue(ContentExport::isSecretSetting('captcha.smartcaptcha_secret'));
        $this->assertTrue(ContentExport::isSecretSetting('service.cron_token'));
        $this->assertTrue(ContentExport::isSecretSetting('mail.password'));
        $this->assertTrue(ContentExport::isSecretSetting('webmention.secret_key'));
    }

    public function testRegularSettingsAreNotFiltered(): void
    {
        $this->assertFalse(ContentExport::isSecretSetting('site.name'));
        $this->assertFalse(ContentExport::isSecretSetting('site.theme'));
        $this->assertFalse(ContentExport::isSecretSetting('design.accent'));
        $this->assertFalse(ContentExport::isSecretSetting('seo.title_template'));
        $this->assertFalse(ContentExport::isSecretSetting('comments.mode'));
    }

    public function testPostExportColumnsAreExplicitAndSkipPasswordHash(): void
    {
        $columns = Entry::EXPORT_COLUMNS;

        $this->assertStringContainsString('`visibility`', $columns);
        $this->assertStringContainsString('`status`', $columns);
        $this->assertStringContainsString('`price`', $columns);
        $this->assertStringContainsString('`currency`', $columns);
        $this->assertStringContainsString('`locale`', $columns);
        $this->assertStringContainsString('`translation_group`', $columns);
        $this->assertStringNotContainsString('password_hash', $columns);
        $this->assertStringNotContainsString('`search_text`', $columns);
        $this->assertStringNotContainsString('*', $columns);
    }

    public function testEngineVersionComesFromVersionFile(): void
    {
        $file = dirname(__DIR__) . '/VERSION';

        $this->assertFileExists($file, 'В корне проекта должен быть файл VERSION');
        $this->assertSame(trim((string) file_get_contents($file)), Version::current());
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', Version::current());
    }

    public function testSchemaDateIsParsedFromMigrationLabel(): void
    {
        $this->assertSame('10.12.2026', Version::schemaDate('20261210200000'));
        $this->assertSame('01.01.2026', Version::schemaDate('20260101000000'));
        $this->assertNull(Version::schemaDate(null));
        $this->assertSame('custom', Version::schemaDate('custom'));
    }
}
