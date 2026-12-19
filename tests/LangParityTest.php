<?php

declare(strict_types=1);

use App\Services\I18n\CatalogLoader;
use App\Services\I18n\Locales;
use PHPUnit\Framework\TestCase;

/**
 * Наборы переводов должны совпадать по ключам: забытая строка — это
 * английский интерфейс с русскими вставками или ключ вместо текста.
 */
final class LangParityTest extends TestCase
{
    /** @return array<string, string> */
    private function load(string $locale): array
    {
        $data = CatalogLoader::loadCore($locale);
        $this->assertNotSame([], $data, "Нет переводов для локали $locale");

        return $data;
    }

    public function testSupportedLocalesHaveSameKeysAsDefault(): void
    {
        $locales = Locales::supported();
        $this->assertGreaterThanOrEqual(2, count($locales));

        $default = Locales::default();
        $base = $this->load($default);
        $baseKeys = array_keys($base);
        sort($baseKeys);

        foreach ($locales as $locale) {
            if ($locale === $default) {
                continue;
            }
            $keys = array_keys($this->load($locale));
            sort($keys);

            $missing = array_values(array_diff($baseKeys, $keys));
            $extra = array_values(array_diff($keys, $baseKeys));

            $this->assertSame([], $missing, "Нет в $locale: " . implode(', ', $missing));
            $this->assertSame([], $extra, "Лишние ключи в $locale: " . implode(', ', $extra));
        }
    }

    public function testNoEmptyTranslations(): void
    {
        foreach (Locales::supported() as $locale) {
            foreach ($this->load($locale) as $key => $value) {
                $this->assertIsString($value, "$locale.$key");
                $this->assertNotSame('', trim($value), "$locale.$key пустой");
            }
        }
    }

    public function testTranslationsHaveNoHtmlTags(): void
    {
        // HTML в переводах нельзя ни экранировать, ни переводить нормально.
        foreach (Locales::supported() as $locale) {
            foreach ($this->load($locale) as $key => $value) {
                if (is_string($value) && preg_match('/<\/?[a-z][a-z0-9]*\b/i', $value)) {
                    $this->fail("$locale.$key содержит HTML: $value");
                }
            }
        }
    }
}
