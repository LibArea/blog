<?php

declare(strict_types=1);

use App\Http\Request;
use App\Http\RequestUri;
use App\Models\HlebRequestAdapter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeRequest.php';

/**
 * Request-обёртка: адаптер HlebRequestAdapter (делегирует Hleb-запросу)
 * и DTO App\Http\Request (чистые данные для тестов и CLI).
 */
final class RequestAdapterTest extends TestCase
{
    public function testHlebAdapterDelegatesToHlebRequest(): void
    {
        $adapter = new HlebRequestAdapter(new FakeRequest([
            'title' => 'Привет',
            'page' => '3',
            'csrf' => '<b>',
        ]));

        $this->assertSame('Привет', $adapter->post('title')->value());
        $this->assertNull($adapter->post('missing')->value());
        $this->assertSame('&lt;b&gt;', $adapter->post('csrf')->asString());
        $this->assertSame(3, $adapter->post('page')->asPositiveInt());
        $this->assertSame(
            ['title' => 'Привет', 'page' => '3', 'csrf' => '<b>'],
            $adapter->allPost(false)
        );
        $this->assertSame('POST', $adapter->getMethod());
        $this->assertTrue($adapter->isMethod('post'));
        $this->assertFalse($adapter->isAjax());
        $this->assertFalse($adapter->acceptsJson());
        $this->assertNull($adapter->get('page'));
        $this->assertNull($adapter->getFiles('file'));
        $this->assertNull($adapter->server('REMOTE_ADDR'));
        $this->assertSame('', $adapter->getHeaderLine('If-None-Match'));
    }

    public function testDtoImplementsContractWithoutFramework(): void
    {
        $request = new Request(
            ['title' => 'Статья'],
            ['tab' => 'seo', 'page' => '7'],
            ['slug' => 'hello'],
            'post',
            '/hello',
            ['If-None-Match' => 'W/abc'],
            ['REMOTE_ADDR' => '127.0.0.1'],
            ['file' => ['name' => 'a.png']],
            true,
            true,
        );

        $this->assertSame('Статья', $request->post('title')->value());
        $this->assertSame(7, $request->get('page')?->asPositiveInt());
        $this->assertNull($request->get('missing'));
        $this->assertSame('hello', $request->param('slug')->value());
        $this->assertSame('POST', $request->getMethod());
        $this->assertTrue($request->isMethod('post'));
        $this->assertFalse($request->isMethod('get'));
        $this->assertInstanceOf(RequestUri::class, $request->getUri());
        $this->assertSame('/hello', $request->getUri()->getPath());
        $this->assertSame('W/abc', $request->getHeaderLine('if-none-match'));
        $this->assertSame('', $request->getHeaderLine('Missing'));
        $this->assertSame('127.0.0.1', $request->server('REMOTE_ADDR'));
        $this->assertNull($request->server('MISSING'));
        $this->assertTrue($request->isAjax());
        $this->assertTrue($request->acceptsJson());
        $this->assertSame(['name' => 'a.png'], $request->getFiles('file'));
        $this->assertNull($request->getFiles('missing'));
    }
}
