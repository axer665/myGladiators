<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Exceptions\HttpException;
use App\Core\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function paths(): array
    {
        return [
            'root' => ['/', '/'],
            'trailing slash' => ['/school/', '/school'],
            'double slashes' => ['//api//school', '/api/school'],
            'empty' => ['', '/'],
        ];
    }

    #[DataProvider('paths')]
    public function testNormalizesPath(string $input, string $expected): void
    {
        self::assertSame($expected, Request::normalizePath($input));
    }

    public function testReadsQueryParameters(): void
    {
        $request = Request::create('GET', '/api/arena/matches?status=open&page=2');

        self::assertSame('/api/arena/matches', $request->path());
        self::assertSame('open', $request->query('status'));
        self::assertSame('2', $request->query('page'));
        self::assertNull($request->query('missing'));
        self::assertSame('fallback', $request->query('missing', 'fallback'));
    }

    public function testParsesJsonBody(): void
    {
        $request = Request::create('POST', '/api/x', ['format' => '1x1', 'n' => 2], ['Content-Type' => 'application/json']);

        self::assertSame(['format' => '1x1', 'n' => 2], $request->body());
        self::assertSame('1x1', $request->input('format'));
    }

    public function testFormBodyIsUsedForNonJsonRequests(): void
    {
        $request = Request::create('POST', '/login', ['login' => 'max']);

        self::assertSame('max', $request->string('login'));
        self::assertSame('', $request->string('missing'));
    }

    public function testStringIgnoresNonScalarValues(): void
    {
        $request = Request::create('POST', '/login', ['login' => ['array']]);

        self::assertSame('', $request->string('login'));
    }

    public function testInvalidJsonIs400(): void
    {
        $request = new Request('POST', '/api/x', [], [], ['Content-Type' => 'application/json'], '{not json');

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('not valid JSON');
        $request->body();
    }

    public function testJsonArrayBodyIsRejected(): void
    {
        $request = new Request('POST', '/api/x', [], [], ['Content-Type' => 'application/json'], '[1,2]');

        try {
            $request->body();
            self::fail('Expected exception');
        } catch (HttpException $e) {
            self::assertSame(400, $e->status());
        }
    }

    public function testEmptyJsonBodyIsEmptyArray(): void
    {
        $request = new Request('POST', '/api/x', [], [], ['Content-Type' => 'application/json; charset=utf-8'], '');

        self::assertSame([], $request->body());
    }

    public function testHeadersAreCaseInsensitive(): void
    {
        $request = Request::create('GET', '/', [], ['X-CSRF-Token' => 'abc']);

        self::assertSame('abc', $request->header('x-csrf-token'));
    }

    public function testWantsJsonForApiPathsAndAcceptHeader(): void
    {
        self::assertTrue(Request::create('GET', '/api/school')->wantsJson());
        self::assertFalse(Request::create('GET', '/apiary')->wantsJson());
        self::assertFalse(Request::create('GET', '/school')->wantsJson());
        self::assertTrue(Request::create('GET', '/school', [], ['Accept' => 'application/json'])->wantsJson());
    }

    public function testRouteParams(): void
    {
        $request = Request::create('GET', '/x');
        $request->setAttribute('route_params', ['id' => '5']);

        self::assertSame('5', $request->param('id'));
        self::assertNull($request->param('other'));
    }
}
