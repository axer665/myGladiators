<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Container;
use App\Core\ErrorHandler;
use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\ValidationException;
use App\Core\Kernel;
use App\Core\Middleware;
use App\Core\Request;
use App\Core\Response;
use App\Core\Routing\Router;
use App\Core\View;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KernelTest extends TestCase
{
    /** @var list<string> */
    public static array $log = [];

    /** @var list<string> */
    private array $errorLog = [];

    protected function setUp(): void
    {
        self::$log = [];
        $this->errorLog = [];
    }

    public function testRunsMiddlewareInOrderAroundHandler(): void
    {
        $router = new Router();
        $router->group('', ['second'], function (Router $r): void {
            $r->get('/items/{id}', function (Request $request): Response {
                self::$log[] = 'handler:' . $request->param('id');

                return new Response('done');
            });
        });

        $response = $this->kernel($router, ['first'])->handle(Request::create('GET', '/items/9'));

        self::assertSame('done', $response->body());
        self::assertSame(
            ['first:before', 'second:before', 'handler:9', 'second:after', 'first:after'],
            self::$log,
        );
    }

    public function testMiddlewareCanShortCircuit(): void
    {
        $router = new Router();
        $router->get('/blocked', function (): Response {
            self::$log[] = 'handler';

            return new Response('should not run');
        })->with('blocker');

        $response = $this->kernel($router)->handle(Request::create('GET', '/blocked'));

        self::assertSame(403, $response->status());
        self::assertSame([], self::$log);
    }

    public function testNotFoundReturnsJsonForApi(): void
    {
        $response = $this->kernel(new Router())->handle(Request::create('GET', '/api/missing'));

        self::assertSame(404, $response->status());
        self::assertSame(['error' => ['code' => 'not_found', 'message' => 'Not found.']], $response->decodedJson());
    }

    public function testNotFoundReturnsHtmlForPages(): void
    {
        $response = $this->kernel(new Router())->handle(Request::create('GET', '/missing'));

        self::assertSame(404, $response->status());
        self::assertStringContainsString('text/html', (string) $response->header('Content-Type'));
        self::assertStringContainsString('Page not found', $response->body());
    }

    public function testMethodNotAllowedSetsAllowHeader(): void
    {
        $router = new Router();
        $router->get('/api/school', fn () => new Response('x'));

        $response = $this->kernel($router)->handle(Request::create('POST', '/api/school'));

        self::assertSame(405, $response->status());
        self::assertSame('GET, HEAD', $response->header('Allow'));
    }

    public function testValidationErrorsAre422WithFields(): void
    {
        $router = new Router();
        $router->post('/api/things', function (): Response {
            throw new ValidationException(['name' => 'Required.']);
        });

        $response = $this->kernel($router)->handle(Request::create('POST', '/api/things'));

        self::assertSame(422, $response->status());
        self::assertSame(
            ['error' => ['code' => 'validation_failed', 'message' => 'The submitted data is invalid.', 'fields' => ['name' => 'Required.']]],
            $response->decodedJson(),
        );
    }

    public function testUnexpectedErrorsAreLoggedButNotExposed(): void
    {
        $router = new Router();
        $router->get('/api/boom', function (): Response {
            throw new RuntimeException('SQLSTATE secret detail in /var/www/backend/app/X.php');
        });

        $response = $this->kernel($router)->handle(Request::create('GET', '/api/boom'));

        self::assertSame(500, $response->status());
        self::assertStringNotContainsString('SQLSTATE', $response->body());
        self::assertStringNotContainsString('/var/www', $response->body());
        self::assertCount(1, $this->errorLog);
        self::assertStringContainsString('SQLSTATE secret detail', $this->errorLog[0]);
    }

    public function testHandlerMustReturnResponse(): void
    {
        $router = new Router();
        $router->get('/api/bad', fn () => 'not a response');

        $response = $this->kernel($router)->handle(Request::create('GET', '/api/bad'));

        self::assertSame(500, $response->status());
    }

    public function testControllerArrayHandlersAreResolvedFromContainer(): void
    {
        $router = new Router();
        $router->get('/api/ping', [FakeController::class, 'ping']);

        $response = $this->kernel($router)->handle(Request::create('GET', '/api/ping'));

        self::assertSame('pong', $response->body());
    }

    /**
     * @param list<string> $global
     */
    private function kernel(Router $router, array $global = []): Kernel
    {
        $container = new Container();
        $container->instance('first', new RecordingMiddleware('first'));
        $container->instance('second', new RecordingMiddleware('second'));
        $container->instance('blocker', new BlockingMiddleware());
        $container->instance(FakeController::class, new FakeController());

        $errorHandler = new ErrorHandler(
            new View(dirname(__DIR__, 3) . '/app/Views'),
            false,
            function (string $line): void {
                $this->errorLog[] = $line;
            },
        );

        return new Kernel($router, $container, $errorHandler, $global);
    }
}

final class RecordingMiddleware implements Middleware
{
    public function __construct(private readonly string $name)
    {
    }

    public function handle(Request $request, callable $next): Response
    {
        KernelTest::$log[] = $this->name . ':before';
        $response = $next($request);
        KernelTest::$log[] = $this->name . ':after';

        return $response;
    }
}

final class BlockingMiddleware implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        throw HttpException::forbidden();
    }
}

final class FakeController
{
    public function ping(Request $request): Response
    {
        return new Response('pong');
    }
}
