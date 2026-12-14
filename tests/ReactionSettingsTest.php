<?php

declare(strict_types=1);

use App\Services\Reactions\ReactionSettings;
use PHPUnit\Framework\TestCase;

final class ReactionSettingsTest extends TestCase
{
    public function testNormalizeKeepsKnownModes(): void
    {
        $this->assertSame('off', ReactionSettings::normalize('off'));
        $this->assertSame('likes', ReactionSettings::normalize('likes'));
        $this->assertSame('reactions', ReactionSettings::normalize('reactions'));
        $this->assertSame('reactions', ReactionSettings::normalize(' REACTIONS '));
    }

    public function testNormalizeFallsBackToOff(): void
    {
        $this->assertSame('off', ReactionSettings::normalize(''));
        $this->assertSame('off', ReactionSettings::normalize('on'));
        $this->assertSame('off', ReactionSettings::normalize('like'));
    }

    public function testLegacyDisabledMeansOff(): void
    {
        $this->assertSame('off', ReactionSettings::resolveLegacy(false, 'reactions'));
        $this->assertSame('off', ReactionSettings::resolveLegacy(false, 'likes'));
    }

    public function testLegacyEnabledUsesOldGlobalMode(): void
    {
        $this->assertSame('reactions', ReactionSettings::resolveLegacy(true, 'reactions'));
        $this->assertSame('likes', ReactionSettings::resolveLegacy(true, 'likes'));
        $this->assertSame('likes', ReactionSettings::resolveLegacy(true, ''));
    }

    public function testKindsForLikesMode(): void
    {
        $this->assertSame(['like'], ReactionSettings::kindsForMode('likes', 'heart,fire'));
        $this->assertSame(['like'], ReactionSettings::kindsForMode('off', 'heart,fire'));
    }

    public function testKindsForReactionsModeUsesConfiguredList(): void
    {
        $this->assertSame(['like', 'fire'], ReactionSettings::kindsForMode('reactions', 'like, fire'));
    }

    public function testKindsIgnoresUnknownAndEmptyConfiguration(): void
    {
        $this->assertSame(['like'], ReactionSettings::kindsForMode('reactions', 'unknown'));
        $this->assertSame(['like'], ReactionSettings::kindsForMode('reactions', ''));
    }

    public function testSettingKeyIsPerTarget(): void
    {
        $this->assertSame('reactions.posts_mode', ReactionSettings::settingKey('post'));
        $this->assertSame('reactions.comments_mode', ReactionSettings::settingKey('comment'));
    }
}
