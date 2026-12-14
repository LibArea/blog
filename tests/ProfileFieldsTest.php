<?php

declare(strict_types=1);

use App\Services\Profile\ProfileFields;
use PHPUnit\Framework\TestCase;

final class ProfileFieldsTest extends TestCase
{
    public function testNormalizeDropsInvalidAndDuplicateKeys(): void
    {
        $fields = ProfileFields::normalize([
            ['key' => 'telegram', 'label' => 'Telegram', 'type' => 'url', 'public' => 1],
            ['key' => 'telegram', 'label' => 'Duplicate', 'type' => 'text'],
            ['key' => 'Bad-Key', 'label' => 'Bad', 'type' => 'text'],
            ['key' => 'about_job', 'label' => '', 'type' => 'text'],
            ['key' => 'city', 'label' => 'Город', 'type' => 'select', 'options' => []],
            ['key' => 'stack', 'label' => 'Стек', 'type' => 'select', 'options' => ['PHP', 'PHP', 'Go']],
        ]);

        $this->assertSame(['telegram', 'stack'], array_keys($fields));
        $this->assertSame('url', $fields['telegram']['type']);
        $this->assertTrue($fields['telegram']['public']);
        $this->assertSame(['PHP', 'Go'], $fields['stack']['options']);
    }

    public function testValidateRequired(): void
    {
        $schema = ['city' => ['key' => 'city', 'label' => 'Город', 'type' => 'text', 'options' => [], 'required' => true, 'public' => true]];

        $this->assertSame(['city' => 'profile.error_required'], ProfileFields::validateValues($schema, []));
        $this->assertSame([], ProfileFields::validateValues($schema, ['city' => 'Москва']));
    }

    public function testValidateUrl(): void
    {
        $schema = ['site' => ['key' => 'site', 'label' => 'Сайт', 'type' => 'url', 'options' => [], 'required' => false, 'public' => true]];

        $this->assertSame(['site' => 'profile.error_url'], ProfileFields::validateValues($schema, ['site' => 'example.com']));
        $this->assertSame(['site' => 'profile.error_url'], ProfileFields::validateValues($schema, ['site' => 'javascript:alert(1)']));
        $this->assertSame([], ProfileFields::validateValues($schema, ['site' => 'https://example.com/me']));
    }

    public function testValidateDate(): void
    {
        $schema = ['born' => ['key' => 'born', 'label' => 'Дата', 'type' => 'date', 'options' => [], 'required' => false, 'public' => false]];

        $this->assertSame(['born' => 'profile.error_date'], ProfileFields::validateValues($schema, ['born' => '2026-02-31']));
        $this->assertSame(['born' => 'profile.error_date'], ProfileFields::validateValues($schema, ['born' => '31.12.2026']));
        $this->assertSame([], ProfileFields::validateValues($schema, ['born' => '2026-12-31']));
    }

    public function testBuiltinFieldsAreReserved(): void
    {
        $builtin = array_column(ProfileFields::builtinFields(), 'key');

        $this->assertContains('username', $builtin);
        $this->assertContains('email', $builtin);
        $this->assertContains('about', $builtin);

        foreach ($builtin as $key) {
            $this->assertTrue(ProfileFields::isReserved($key), $key);
        }

        $this->assertTrue(ProfileFields::isReserved('About'));
        $this->assertTrue(ProfileFields::isReserved('password'));
        $this->assertFalse(ProfileFields::isReserved('telegram'));
    }

    public function testValidateSelectAndLength(): void
    {
        $schema = [
            'level' => ['key' => 'level', 'label' => 'Уровень', 'type' => 'select', 'options' => ['junior', 'senior'], 'required' => false, 'public' => true],
            'bio' => ['key' => 'bio', 'label' => 'О себе', 'type' => 'text', 'options' => [], 'required' => false, 'public' => true],
        ];

        $this->assertSame(['level' => 'profile.error_choice'], ProfileFields::validateValues($schema, ['level' => 'middle']));
        $this->assertSame([], ProfileFields::validateValues($schema, ['level' => 'senior']));
        $this->assertSame(['bio' => 'profile.error_too_long'], ProfileFields::validateValues($schema, ['bio' => str_repeat('x', 501)]));
    }
}
