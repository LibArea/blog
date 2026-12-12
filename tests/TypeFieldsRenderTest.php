<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Общий рендер полей типа: `admin/parts/type-fields.twig`.
 *
 * Форма админки строится по описанию полей, а не по разметке конкретного типа.
 * Тест фиксирует все поддерживаемые виды полей и экранирование значений.
 */
final class TypeFieldsRenderTest extends TestCase
{
    private function render(array $defs, array $values, string $prefix = 'p1'): string
    {
        $loader = new FilesystemLoader(dirname(__DIR__) . '/themes/default');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('__', static function (string $key): string {
            return [
                'admin.question_answer' => 'Ответ автора',
                'admin.question_answer_hint' => 'Виден на странице вопроса.',
            ][$key] ?? $key;
        }));

        return $twig->createTemplate(
            "{% import 'admin/parts/type-fields.twig' as typeFields %}"
            . '{{ typeFields.render(defs, values, prefix) }}'
        )->render(['defs' => $defs, 'values' => $values, 'prefix' => $prefix]);
    }

    public function testTextFieldUsesValueAndTranslatedLabel(): void
    {
        $html = $this->render(
            ['question_answer' => ['type' => 'text', 'label' => 'admin.question_answer', 'help' => 'admin.question_answer_hint']],
            ['question_answer' => 'Ответ автора.']
        );

        $this->assertStringContainsString('id="p1-question_answer"', $html);
        $this->assertStringContainsString('name="question_answer"', $html);
        $this->assertStringContainsString('Ответ автора.', $html);
        $this->assertMatchesRegularExpression('/Ответ автора\\s*<\/label>/', $html);
        $this->assertStringContainsString('Виден на странице вопроса.', $html);
        $this->assertStringContainsString('<textarea', $html);
    }

    public function testSelectMarksCurrentOption(): void
    {
        $html = $this->render(
            ['mood' => ['type' => 'select', 'label' => 'Настроение', 'options' => ['good' => 'Хорошо', 'bad' => 'Плохо']]],
            ['mood' => 'bad']
        );

        $this->assertMatchesRegularExpression('/value="bad"\s+selected/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="good"\s+selected/', $html);
        $this->assertStringContainsString('Хорошо', $html);
    }

    public function testBoolFieldIsCheckbox(): void
    {
        $on = $this->render(['pinned' => ['type' => 'bool', 'label' => 'Закрепить']], ['pinned' => true]);
        $off = $this->render(['pinned' => ['type' => 'bool', 'label' => 'Закрепить']], ['pinned' => false]);

        $this->assertStringContainsString('type="checkbox"', $on);
        $this->assertStringContainsString('checked', $on);
        $this->assertStringNotContainsString('checked', $off);
    }

    public function testIntAndStringFields(): void
    {
        $html = $this->render(
            [
                'rating' => ['type' => 'int', 'label' => 'Оценка'],
                'source' => ['type' => 'string', 'label' => 'Источник'],
            ],
            ['rating' => 5, 'source' => 'Хабр']
        );

        $this->assertStringContainsString('type="number"', $html);
        $this->assertStringContainsString('value="5"', $html);
        $this->assertStringContainsString('value="Хабр"', $html);
    }

    public function testValueIsEscaped(): void
    {
        $html = $this->render(
            ['source' => ['type' => 'string', 'label' => 'Источник']],
            ['source' => '<script>alert(1)</script>']
        );

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testDefaultIsUsedWhenValueMissing(): void
    {
        $html = $this->render(
            ['rating' => ['type' => 'int', 'label' => 'Оценка', 'default' => 3]],
            []
        );

        $this->assertStringContainsString('value="3"', $html);
    }

    public function testEmptyDefinitionsRenderNothing(): void
    {
        $this->assertSame('', trim($this->render([], [])));
    }
}
