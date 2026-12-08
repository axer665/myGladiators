<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Clock;
use App\Core\Container;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Kernel;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session\ArraySession;
use App\Core\Session\Session;

/**
 * Simulates one browser: a fresh application container per request
 * (like PHP-FPM) sharing one session (like a session cookie).
 */
final class Browser
{
    public readonly ArraySession $session;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        private readonly Database $db,
        private readonly ?Clock $clock = null,
    ) {
        $this->session = new ArraySession();
    }

    public function get(string $uri, array $headers = []): Response
    {
        return $this->send(Request::create('GET', $uri, [], $headers));
    }

    /**
     * Form POST with the session's CSRF token added automatically.
     *
     * @param array<string, mixed> $fields
     */
    public function post(string $uri, array $fields = [], bool $withCsrf = true): Response
    {
        if ($withCsrf) {
            $fields['_csrf'] = $this->csrfToken();
        }

        return $this->send(Request::create('POST', $uri, $fields));
    }

    /**
     * JSON POST with the CSRF token in the X-CSRF-Token header.
     *
     * @param array<string, mixed> $body
     */
    public function postJson(string $uri, array $body = [], bool $withCsrf = true): Response
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        if ($withCsrf) {
            $headers[Csrf::HEADER] = $this->csrfToken();
        }

        return $this->send(Request::create('POST', $uri, $body, $headers));
    }

    public function csrfToken(): string
    {
        return (new Csrf($this->session))->token();
    }

    public function send(Request $request): Response
    {
        return $this->container()->get(Kernel::class)->handle($request);
    }

    private function container(): Container
    {
        $build = require dirname(__DIR__, 2) . '/bootstrap/services.php';
        $container = $build($this->config);
        $container->instance(Session::class, $this->session);
        $container->instance(Database::class, $this->db);
        if ($this->clock !== null) {
            $container->instance(Clock::class, $this->clock);
        }

        return $container;
    }
}
