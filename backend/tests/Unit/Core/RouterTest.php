<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Exceptions\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Routing\Router;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private static function handler(): \Closure
    {
        return static fn (Request $r): Response => new Response('ok');
    }

    public function testMatchesStaticRoute(): void
    {
        $router = new Router();
        $router->get('/api/school', self::handler());

        $match = $router->match('GET', '/api/school');

        self::assertSame('/api/school', $match->route->pattern());
        self::assertSame([], $match->params);
    }

    public function testExtractsPathParameters(): void
    {
        $router = new Router();
        $router->post('/api/arena/matches/{id}/join', self::handler());

        $match = $router->match('POST', '/api/arena/matches/42/join');

        self::assertSame(['id' => '42'], $match->params);
    }

    public function testExtractsMultipleParameters(): void
    {
        $router = new Router();
        $router->get('/a/{first}/b/{second}', self::handler());

        self::assertSame(['first' => 'x', 'second' => 'y'], $router->match('GET', '/a/x/b/y')->params);
    }

    public function testParameterDoesNotMatchAcrossSegments(): void
    {
        $router = new Router();
        $router->get('/api/gladiators/{id}', self::handler());

        $this->expectHttpStatus(404, fn () => $router->match('GET', '/api/gladiators/1/release'));
    }

    public function testRegexConstraint(): void
    {
        $router = new Router();
        $router->get('/api/gladiators/{id:\d+}', self::handler());

        self::assertSame(['id' => '7'], $router->match('GET', '/api/gladiators/7')->params);
        $this->expectHttpStatus(404, fn () => $router->match('GET', '/api/gladiators/abc'));
    }

    public function testLiteralCharactersAreEscaped(): void
    {
        $router = new Router();
        $router->get('/files/report.json', self::handler());

        $this->expectHttpStatus(404, fn () => $router->match('GET', '/files/reportXjson'));
        self::assertSame('/files/report.json', $router->match('GET', '/files/report.json')->route->pattern());
    }

    public function testParametersAreUrlDecoded(): void
    {
        $router = new Router();
        $router->get('/users/{name}', self::handler());

        self::assertSame(['name' => 'a b'], $router->match('GET', '/users/a%20b')->params);
    }

    public function testUnknownPathIs404(): void
    {
        $router = new Router();
        $router->get('/', self::handler());

        $this->expectHttpStatus(404, fn () => $router->match('GET', '/missing'));
    }

    public function testWrongMethodIs405WithAllowHeader(): void
    {
        $router = new Router();
        $router->get('/login', self::handler());
        $router->post('/login', self::handler());
        $router->get('/logout', self::handler());

        try {
            $router->match('PUT', '/login');
            self::fail('Expected 405');
        } catch (HttpException $e) {
            self::assertSame(405, $e->status());
            self::assertSame('GET, POST, HEAD', $e->headers()['Allow']);
        }
    }

    public function testHeadIsAnsweredByGetRoute(): void
    {
        $router = new Router();
        $router->get('/', self::handler());

        self::assertSame('GET', $router->match('HEAD', '/')->route->method());
    }

    public function testGroupsApplyPrefixAndMiddlewareAndCanNest(): void
    {
        $router = new Router();
        $router->group('/api', ['A'], function (Router $r): void {
            $r->get('/open', self::handler());
            $r->group('/admin', ['B'], function (Router $r): void {
                $r->get('/stats', self::handler())->with('C');
            });
        });
        $router->get('/outside', self::handler());

        self::assertSame(['A'], $router->match('GET', '/api/open')->route->middleware());
        self::assertSame(['A', 'B', 'C'], $router->match('GET', '/api/admin/stats')->route->middleware());
        self::assertSame([], $router->match('GET', '/outside')->route->middleware());
    }

    public function testFirstRegisteredRouteWins(): void
    {
        $router = new Router();
        $router->get('/items/new', self::handler());
        $router->get('/items/{id}', self::handler());

        self::assertSame('/items/new', $router->match('GET', '/items/new')->route->pattern());
    }

    public function testDuplicateParameterNamesAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Router())->get('/a/{id}/b/{id}', self::handler());
    }

    private function expectHttpStatus(int $status, callable $callback): void
    {
        try {
            $callback();
            self::fail("Expected HTTP {$status}");
        } catch (HttpException $e) {
            self::assertSame($status, $e->status());
        }
    }
}
