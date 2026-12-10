<?php

declare(strict_types=1);

use App\Services\Security\SpamChecker;
use PHPUnit\Framework\TestCase;

final class SpamCheckerTest extends TestCase
{
    private function ctx(array $overrides = []): array
    {
        return $overrides + [
            'content' => 'Обычный комментарий',
            'is_guest' => true,
            'seconds' => 30,
            'honeypot' => '',
            'links' => 0,
            'mode' => 'soft',
            'honeypot_enabled' => true,
            'min_seconds' => 3,
            'max_links' => 2,
            'stopwords' => '',
        ];
    }

    public function testOffModeSkipsChecks(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['mode' => 'off', 'honeypot' => 'bot']));

        $this->assertSame(SpamChecker::HAM, $result['verdict']);
        $this->assertSame('off', $result['reason']);
    }

    public function testCleanCommentIsHam(): void
    {
        $result = SpamChecker::evaluate($this->ctx());

        $this->assertSame(SpamChecker::HAM, $result['verdict']);
    }

    public function testHoneypotIsAlwaysSpam(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['honeypot' => 'http://spam.example']));
        $this->assertSame(SpamChecker::SPAM, $result['verdict']);
        $this->assertSame('honeypot', $result['reason']);

        $strict = SpamChecker::evaluate($this->ctx(['mode' => 'strict', 'honeypot' => 'x']));
        $this->assertSame(SpamChecker::SPAM, $strict['verdict']);
    }

    public function testDisabledHoneypotIgnoresField(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['honeypot' => 'bot', 'honeypot_enabled' => false]));

        $this->assertSame(SpamChecker::HAM, $result['verdict']);
    }

    public function testTooFastInSoftModeGoesToModeration(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['seconds' => 1]));

        $this->assertSame(SpamChecker::PENDING, $result['verdict']);
        $this->assertSame('too_fast', $result['reason']);
    }

    public function testTooFastInStrictModeIsSpam(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['seconds' => 1, 'mode' => 'strict']));

        $this->assertSame(SpamChecker::SPAM, $result['verdict']);
    }

    public function testMissingTimestampIsSuspiciousForGuest(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['seconds' => null]));

        $this->assertSame(SpamChecker::PENDING, $result['verdict']);
        $this->assertSame('no_timestamp', $result['reason']);
    }

    public function testRegisteredUserSkipsTimingChecks(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['is_guest' => false, 'seconds' => null]));

        $this->assertSame(SpamChecker::HAM, $result['verdict']);
    }

    public function testTooManyLinksAreSuspicious(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['links' => 3]));

        $this->assertSame(SpamChecker::PENDING, $result['verdict']);
        $this->assertSame('links', $result['reason']);
    }

    public function testZeroLinkLimitRejectsAnyLink(): void
    {
        $result = SpamChecker::evaluate($this->ctx(['links' => 1, 'max_links' => 0]));

        $this->assertSame(SpamChecker::PENDING, $result['verdict']);
    }

    public function testStopwordSendsToModerationInSoftMode(): void
    {
        $result = SpamChecker::evaluate($this->ctx([
            'content' => 'Купите дешёвые КРЕДИТЫ сейчас',
            'stopwords' => "казино\nкредиты",
        ]));

        $this->assertSame(SpamChecker::PENDING, $result['verdict']);
        $this->assertSame('stopword', $result['reason']);
    }

    public function testStopwordIsSpamInStrictMode(): void
    {
        $result = SpamChecker::evaluate($this->ctx([
            'content' => 'займы без отказа',
            'stopwords' => 'займы',
            'mode' => 'strict',
        ]));

        $this->assertSame(SpamChecker::SPAM, $result['verdict']);
    }

    public function testLinkCountRecognisesUrlsAndWww(): void
    {
        $this->assertSame(0, SpamChecker::linkCount('текст без ссылок'));
        $this->assertSame(1, SpamChecker::linkCount('см. https://example.com'));
        $this->assertSame(2, SpamChecker::linkCount('https://a.ru и www.b.ru'));
    }

    public function testMatchedStopwordIsCaseInsensitive(): void
    {
        $this->assertSame('кредит', SpamChecker::matchedStopword('КРЕДИТЫ', "кредит\nзаймы"));
        $this->assertNull(SpamChecker::matchedStopword('обычный текст', "кредит\nзаймы"));
    }
}
