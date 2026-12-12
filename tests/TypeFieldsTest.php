<?php

declare(strict_types=1);

use App\Services\Admin\TypeFields;
use App\Services\Content\PostTypes;
use PHPUnit\Framework\TestCase;

/**
 * Поля типа: описание в конфиге и приведение значений.
 */
final class TypeFieldsTest extends TestCase
{
    protected function tearDown(): void
    {
        PostTypes::forget();
    }

    public function testQuestionDeclaresAnswerField(): void
    {
        $fields = PostTypes::fields('question');

        $this->assertArrayHasKey('question_answer', $fields);
        $this->assertSame('text', $fields['question_answer']['type']);
        $this->assertSame('admin.question_answer', $fields['question_answer']['label']);
    }

    public function testTypeWithoutFieldsReturnsEmptyList(): void
    {
        $this->assertSame([], PostTypes::fields('post'));
        $this->assertSame([], PostTypes::fields('unknown'));
    }

    public function testCastStringTrimsAndDropsEmpty(): void
    {
        $this->assertSame('текст', TypeFields::cast('string', '  текст  '));
        $this->assertNull(TypeFields::cast('string', '   '));
    }

    public function testCastTextKeepsMultiline(): void
    {
        $this->assertSame("строка 1\nстрока 2", TypeFields::cast('text', " строка 1\nстрока 2 "));
    }

    public function testCastIntAndBool(): void
    {
        $this->assertSame(7, TypeFields::cast('int', '7'));
        $this->assertNull(TypeFields::cast('int', ''));

        $this->assertTrue(TypeFields::cast('bool', '1'));
        $this->assertTrue(TypeFields::cast('bool', 'on'));
        $this->assertFalse(TypeFields::cast('bool', '0'));
    }

    public function testCastSelectDropsEmpty(): void
    {
        $this->assertSame('green', TypeFields::cast('select', 'green'));
        $this->assertNull(TypeFields::cast('select', ''));
    }
}
