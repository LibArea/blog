<?php

declare(strict_types=1);

use App\Services\Themes\MyBlogTwigExtension;
use PHPUnit\Framework\TestCase;

final class JsonScriptTest extends TestCase
{
    public function testClosingScriptTagIsEscaped(): void
    {
        $json = '{"blocks":[{"type":"paragraph","data":{"text":"</script><script>alert(1)</script>"}}]}';

        $out = MyBlogTwigExtension::jsonScript($json);

        $this->assertStringNotContainsString('</script>', $out);
        $this->assertStringContainsString('\u003C', $out);
    }

    public function testDataSurvivesRoundTrip(): void
    {
        $text = 'тест </script> и <b>x</b>';
        $json = (string) json_encode(['blocks' => [['data' => ['text' => $text]]]], JSON_UNESCAPED_UNICODE);

        $decoded = json_decode(MyBlogTwigExtension::jsonScript($json), true);

        $this->assertSame($text, $decoded['blocks'][0]['data']['text']);
    }

    public function testNullLiteralStaysNull(): void
    {
        $this->assertSame('null', MyBlogTwigExtension::jsonScript('null'));
    }

    public function testEmptyAndBrokenJsonBecomeNull(): void
    {
        $this->assertSame('null', MyBlogTwigExtension::jsonScript(''));
        $this->assertSame('null', MyBlogTwigExtension::jsonScript('{не json'));
        $this->assertSame('null', MyBlogTwigExtension::jsonScript(null));
    }

    public function testArrayIsEncoded(): void
    {
        $this->assertSame(
            '{"blocks":[],"time":0}',
            MyBlogTwigExtension::jsonScript(['blocks' => [], 'time' => 0])
        );
    }
}
