<?php

declare(strict_types=1);

use App\Services\Content\PostTypes;
use App\Services\Content\TypeDefinition;
use PHPUnit\Framework\TestCase;

/**
 * Объектная прослойка типов (аддитивная): TypeDefinition.
 *
 * Тест фиксирует, что объектное представление согласовано с существующим
 * массивным API PostTypes, и что новый слой ничего не ломает: same значения,
 * same дефолты, имутабельность.
 */
final class TypeDefinitionTest extends TestCase
{
    protected function tearDown(): void
    {
        PostTypes::useTypes(null);
        PostTypes::forget();
    }

    public function testDefinitionMatchesArrayApi(): void
    {
        foreach (PostTypes::all() as $type => $config) {
            $definition = PostTypes::definition($type);
            $this->assertInstanceOf(TypeDefinition::class, $definition);

            $this->assertSame($type, $definition->key());
            $this->assertSame($config['capability'], $definition->capability());
            $this->assertSame((int) $config['priority'], $definition->priority());
            $this->assertSame((bool) $config['feed'], $definition->inFeed());
            $this->assertSame((bool) $config['search'], $definition->inSearch());
            $this->assertSame((bool) $config['sitemap'], $definition->inSitemap());
            $this->assertSame((bool) $config['comments'], $definition->hasComments());
            $this->assertSame((bool) $config['public'], $definition->isPublic());
            $this->assertSame(PostTypes::url($type, 'slug'), $definition->urlForSlug('slug'));
            $this->assertSame(PostTypes::template($type), $definition->template());
        }
    }

    public function testUnknownTypeHasNoDefinition(): void
    {
        $this->assertNull(PostTypes::definition('missing'));
    }

    public function testDefinitionsCollections(): void
    {
        $definitions = PostTypes::definitions();

        $this->assertSame(array_keys(PostTypes::all()), array_keys($definitions));
        $this->assertContainsOnlyInstancesOf(TypeDefinition::class, $definitions);
    }

    public function testFieldAccess(): void
    {
        PostTypes::useTypes([
            'review' => PostTypes::normalizeType('review', [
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

        $review = PostTypes::definition('review');
        $this->assertNotNull($review);
        $this->assertTrue($review->hasField('score'));
        $this->assertFalse($review->hasField('missing'));
        $this->assertTrue($review->moderation());
        $this->assertSame('/reviews/good', $review->urlForSlug('good'));
    }

    public function testDefinitionIsImmutable(): void
    {
        $definition = PostTypes::definition('post');
        $this->assertNotNull($definition);

        $ref = new \ReflectionClass(TypeDefinition::class);
        foreach ($ref->getProperties() as $property) {
            $this->assertTrue($property->isReadOnly(), 'свойство ' . $property->getName() . ' должно быть readonly');
        }
    }
}
