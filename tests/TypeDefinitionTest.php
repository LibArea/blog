<?php

declare(strict_types=1);

use App\Services\Content\EntryTypes;
use App\Services\Content\EntryTypesService;
use App\Services\Content\TypeDefinition;
use PHPUnit\Framework\TestCase;

/**
 * Объектная прослойка типов (аддитивная): TypeDefinition.
 *
 * Тест фиксирует, что объектное представление согласовано с существующим
 * массивным API EntryTypes, и что новый слой ничего не ломает: same значения,
 * same дефолты, имутабельность.
 */
final class TypeDefinitionTest extends TestCase
{
    protected function tearDown(): void
    {
        EntryTypes::useTypes(null);
        EntryTypes::forget();
    }

    public function testDefinitionMatchesArrayApi(): void
    {
        foreach (EntryTypes::all() as $type => $config) {
            $definition = EntryTypes::definition($type);
            $this->assertInstanceOf(TypeDefinition::class, $definition);

            $this->assertSame($type, $definition->key());
            $this->assertSame($config['capability'], $definition->capability());
            $this->assertSame((int) $config['priority'], $definition->priority());
            $this->assertSame((bool) $config['feed'], $definition->inFeed());
            $this->assertSame((bool) $config['search'], $definition->inSearch());
            $this->assertSame((bool) $config['sitemap'], $definition->inSitemap());
            $this->assertSame((bool) $config['comments'], $definition->hasComments());
            $this->assertSame((bool) $config['public'], $definition->isPublic());
            $this->assertSame(EntryTypes::url($type, 'slug'), $definition->urlForSlug('slug'));
            $this->assertSame(EntryTypes::template($type), $definition->template());
        }
    }

    public function testUnknownTypeHasNoDefinition(): void
    {
        $this->assertNull(EntryTypes::definition('missing'));
    }

    public function testDefinitionsCollections(): void
    {
        $definitions = (new EntryTypesService(SettingsFactory::make()))->definitions();

        $this->assertSame(array_keys(EntryTypes::all()), array_keys($definitions));
        $this->assertContainsOnlyInstancesOf(TypeDefinition::class, $definitions);
    }

    public function testFieldAccess(): void
    {
        EntryTypes::useTypes([
            'review' => EntryTypes::normalizeType('review', [
                'label' => 'Отзыв',
                'route' => '/reviews/{slug}',
                'template' => 'blog/page',
                'capability' => 'content.edit',
                'moderation' => true,
                'fields' => [
                    'score' => ['type' => 'int', 'label' => 'Оценка'],
                ],
            ]),
        ]);

        $review = EntryTypes::definition('review');
        $this->assertNotNull($review);
        $this->assertTrue($review->hasField('score'));
        $this->assertFalse($review->hasField('missing'));
        $this->assertTrue($review->moderation());
        $this->assertSame('/reviews/good', $review->urlForSlug('good'));
    }

    public function testDefinitionIsImmutable(): void
    {
        $definition = EntryTypes::definition('post');
        $this->assertNotNull($definition);

        $ref = new \ReflectionClass(TypeDefinition::class);
        foreach ($ref->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly(), 'свойство ' . $property->getName() . ' должно быть readonly');
        }
    }
}
