<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Routing\Router;
use Closure;
use RuntimeException;
use Throwable;

/**
 * Turns a Request into a Response: route matching, middleware pipeline,
 * handler invocation and error mapping.
 */
final class Kernel
{
    /**
     * @param list<string> $globalMiddleware middleware class names run for every matched route
     */
    public function __construct(
        private readonly Router $router,
        private readonly Container $container,
        private readonly ErrorHandler $errorHandler,
        private readonly array $globalMiddleware = [],
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            $match = $this->router->match($request->method(), $request->path());
            $request->setAttribute('route_params', $match->params);

            $middleware = [...$this->globalMiddleware, ...$match->route->middleware()];
            $handler = $match->route->handler();

            return $this->runPipeline(
                $middleware,
                $request,
                fn (Request $r): Response => $this->callHandler($handler, $r),
            );
        } catch (Throwable $e) {
            return $this->errorHandler->render($e, $request);
        }
    }

    /**
     * @param list<string> $middleware
     * @param Closure(Request): Response $handler
     */
    private function runPipeline(array $middleware, Request $request, Closure $handler): Response
    {
        $next = $handler;

        foreach (array_reverse($middleware) as $class) {
            $instance = $this->container->get($class);
            if (!$instance instanceof Middleware) {
                throw new RuntimeException("{$class} is not a middleware.");
            }

            $inner = $next;
            $next = static fn (Request $r): Response => $instance->handle($r, $inner);
        }

        return $next($request);
    }

    /**
     * @param array{0: class-string, 1: string}|Closure $handler
     */
    private function callHandler(array|Closure $handler, Request $request): Response
    {
        if ($handler instanceof Closure) {
            $response = $handler($request);
        } else {
            [$class, $method] = $handler;
            $response = $this->container->get($class)->{$method}($request);
        }

        if (!$response instanceof Response) {
            throw new RuntimeException('Route handlers must return a Response.');
        }

        return $response;
    }
}
