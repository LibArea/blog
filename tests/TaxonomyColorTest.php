<?php

declare(strict_types=1);

use App\Models\Taxonomy;
use PHPUnit\Framework\TestCase;

final class TaxonomyColorTest extends TestCase
{
    public function testKnownPaletteKeysPass(): void
    {
        foreach (Taxonomy::COLORS as $color) {
            $this->assertSame($color, Taxonomy::normalizeColor($color));
        }
    }

    public function testUnknownAndMaliciousValuesBecomeNull(): void
    {
        $this->assertNull(Taxonomy::normalizeColor('brown'));
        $this->assertNull(Taxonomy::normalizeColor('GREEN'));
        $this->assertNull(Taxonomy::normalizeColor('#00ff00'));
        $this->assertNull(Taxonomy::normalizeColor('green; background:url(//evil)'));
        $this->assertNull(Taxonomy::normalizeColor('red" onmouseover="alert(1)'));
        $this->assertNull(Taxonomy::normalizeColor(''));
        $this->assertNull(Taxonomy::normalizeColor(null));
    }

    public function testPaletteHasNoDuplicates(): void
    {
        $this->assertSame(Taxonomy::COLORS, array_values(array_unique(Taxonomy::COLORS)));
    }
}
