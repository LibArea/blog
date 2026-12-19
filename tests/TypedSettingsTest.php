<?php

declare(strict_types=1);

use App\Contracts\SettingsRepository;
use App\Models\Settings;
use App\Services\Settings\SettingDefinition;
use App\Services\Settings\SettingsSchema;
use App\Services\Settings\SettingType;
use App\Services\Settings\TypedSettings;
use PHPUnit\Framework\TestCase;

/**
 * Типизированные настройки и контракт хранилища.
 */
final class TypedSettingsTest extends TestCase
{
    protected function tearDown(): void
    {
        SettingsSchema::clear();
    }

    public function testSchemaMatchesLegacyDefaults(): void
    {
        $schema = new SettingsSchema();

        $this->assertSame(Settings::DEFAULTS, $schema->defaults());
        $this->assertSame(SettingType::Bool, $schema->type('comments.enabled'));
        $this->assertSame(SettingType::Int, $schema->type('site.posts_per_page'));
        $this->assertSame(SettingType::Enum, $schema->type('site.access_mode'));
        $this->assertSame(SettingType::List, $schema->type('reactions.kinds'));
        $this->assertSame(SettingType::Json, $schema->type('plugins.trusted_keys'));
        $this->assertSame(SettingType::String, $schema->type('plugin.demo.custom'));
        $this->assertSame('10', $schema->default('site.posts_per_page'));
        $this->assertSame('fallback', $schema->default('unknown.key', 'fallback'));
    }

    public function testDefinitionNormalizesValues(): void
    {
        $bool = new SettingDefinition('demo.flag', SettingType::Bool, '0');
        $int = new SettingDefinition('demo.count', SettingType::Int, '0');
        $enum = new SettingDefinition('demo.mode', SettingType::Enum, 'soft', ['soft', 'strict']);
        $list = new SettingDefinition('demo.list', SettingType::List, '');
        $json = new SettingDefinition('demo.json', SettingType::Json, '');

        $this->assertSame('1', $bool->normalize('true'));
        $this->assertSame('0', $bool->normalize('0'));
        $this->assertSame('42', $int->normalize('42'));
        $this->assertSame('strict', $enum->normalize(' strict '));
        $this->assertSame('soft', $enum->normalize('unknown'));
        $this->assertSame('a,b', $list->normalize(['a', ' b ', '']));
        $this->assertSame('like,fire', $list->normalize('like, fire'));
        $this->assertSame('{"a":1}', $json->normalize(['a' => 1]));
    }

    public function testTypedSettingsReadsAndWritesThroughRepository(): void
    {
        $repository = new InMemorySettingsRepository([
            'site.name' => 'My site',
            'comments.enabled' => '1',
            'comments.max_depth' => '99',
            'reactions.kinds' => 'like, fire',
            'plugins.trusted_keys' => '{"k":"v"}',
            'webmention.enabled' => '0',
        ]);
        $settings = new TypedSettings($repository, new SettingsSchema());

        $this->assertSame('My site', $settings->string('site.name'));
        $this->assertTrue($settings->bool('comments.enabled'));
        $this->assertFalse($settings->bool('webmention.enabled'));
        $this->assertSame(5, $settings->int('comments.max_depth', 1, 5));
        $this->assertSame(['like', 'fire'], $settings->list('reactions.kinds'));
        $this->assertSame(['k' => 'v'], $settings->json('plugins.trusted_keys'));

        $settings->set('comments.enabled', false);
        $settings->set('site.posts_per_page', '25');
        $settings->setMany([
            'site.access_mode' => 'invalid',
            'design.font' => 'sans',
            'plugin.demo.option' => 'value',
        ]);

        $this->assertSame('0', $repository->get('comments.enabled'));
        $this->assertSame('25', $repository->get('site.posts_per_page'));
        $this->assertSame('open', $repository->get('site.access_mode'));
        $this->assertSame('sans', $repository->get('design.font'));
        $this->assertSame('value', $repository->get('plugin.demo.option'));
        $this->assertSame('open', $settings->withDefaults()['site.access_mode']);
    }

    public function testRemovePrefixAndCacheReset(): void
    {
        $repository = new InMemorySettingsRepository([
            'design.accent' => '#000000',
            'design.font' => 'serif',
            'site.name' => 'My site',
        ]);
        $settings = new TypedSettings($repository, new SettingsSchema());

        $this->assertSame(2, $settings->removePrefix('design.'));
        $this->assertNull($settings->get('design.accent'));
        $this->assertSame('#4f46e5', $settings->value('design.accent'));
        $settings->clearCache();
        $this->assertTrue($repository->cleared);
    }
}

final class InMemorySettingsRepository implements SettingsRepository
{
    public bool $cleared = false;

    /** @param array<string, string> $values */
    public function __construct(private array $values = [])
    {
    }

    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    public function set(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    public function setMany(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->values[$key] = (string) $value;
        }
    }

    public function removePrefix(string $prefix): int
    {
        $removed = 0;
        foreach (array_keys($this->values) as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                unset($this->values[$key]);
                $removed++;
            }
        }

        return $removed;
    }

    public function clearCache(): void
    {
        $this->cleared = true;
    }
}
