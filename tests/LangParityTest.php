<?php

declare(strict_types=1);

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
        $path = dirname(__DIR__) . '/app/Lang/' . $locale . '.php';
        $this->assertFileExists($path);

        $data = require $path;
        $this->assertIsArray($data);

        return $data;
    }

    public function testRussianAndEnglishHaveSameKeys(): void
    {
        $ru = $this->load('ru');
        $en = $this->load('en');

        $ruKeys = array_keys($ru);
        $enKeys = array_keys($en);
        sort($ruKeys);
        sort($enKeys);

        $missingInEn = array_values(array_diff($ruKeys, $enKeys));
        $missingInRu = array_values(array_diff($enKeys, $ruKeys));

        $this->assertSame([], $missingInEn, 'Нет в en.php: ' . implode(', ', $missingInEn));
        $this->assertSame([], $missingInRu, 'Нет в ru.php: ' . implode(', ', $missingInRu));
    }

    public function testNoEmptyTranslations(): void
    {
        foreach (['ru', 'en'] as $locale) {
            foreach ($this->load($locale) as $key => $value) {
                $this->assertIsString($value, "$locale.$key");
                $this->assertNotSame('', trim($value), "$locale.$key пустой");
            }
        }
    }

    public function testTranslationsHaveNoHtmlTags(): void
    {
        // HTML в переводах нельзя ни экранировать, ни переводить нормально.
        foreach (['ru', 'en'] as $locale) {
            foreach ($this->load($locale) as $key => $value) {
                if (is_string($value) && preg_match('/<\/?[a-z][a-z0-9]*\b/i', $value)) {
                    $this->fail("$locale.$key содержит HTML: $value");
                }
            }
        }
    }
}
