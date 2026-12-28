<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Админка вопросов предназначена только для ролей с правом управления.
 */
final class AdminQuestionsTemplateTest extends TestCase
{
    public function testActionButtonsRequireContentEdit(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__) . '/themes/default/admin/questions/index.twig');

        $this->assertStringContainsString("{% set canManageQuestions = auth.can('content.edit') %}", $template);
        $this->assertStringContainsString("{% if canManageQuestions %}", $template);
        $this->assertSame(2, substr_count($template, '{% if canManageQuestions %}'));
        $this->assertStringContainsString("route('admin.type.edit', {type: 'question', id: q.id})", $template);
    }
}
