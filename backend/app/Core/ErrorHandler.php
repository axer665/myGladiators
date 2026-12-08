<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Exceptions\BusinessRuleException;
use App\Core\Exceptions\HttpException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use Closure;
use Throwable;

/**
 * Converts exceptions into safe responses.
 *
 * Only HttpException and ValidationException messages reach the client.
 * Anything else is logged and answered with a generic 500, so SQL, paths,
 * and stack traces are never exposed (unless debug mode is on).
 */
final class ErrorHandler
{
    /**
     * @param Closure(string): void|null $logger defaults to error_log()
     */
    public function __construct(
        private readonly View $view,
        private readonly bool $debug = false,
        private readonly ?Closure $logger = null,
    ) {
    }

    public function render(Throwable $e, Request $request): Response
    {
        $fields = [];
        $headers = [];

        if ($e instanceof HttpException) {
            $status = $e->status();
            $code = $e->errorCode();
            $message = $e->getMessage();
            $headers = $e->headers();
        } elseif ($e instanceof BusinessRuleException) {
            $status = 409;
            $code = $e->errorCode();
            $message = $e->getMessage();
        } elseif ($e instanceof NotFoundException) {
            $status = 404;
            $code = 'not_found';
            $message = $e->getMessage() !== '' ? $e->getMessage() : 'Not found.';
        } elseif ($e instanceof ValidationException) {
            $status = 422;
            $code = 'validation_failed';
            $message = $e->getMessage();
            $fields = $e->errors();
        } else {
            $this->log($e);
            $status = 500;
            $code = 'server_error';
            $message = 'Something went wrong. Please try again later.';
        }

        $response = $request->wantsJson()
            ? $this->jsonResponse($status, $code, $message, $fields, $e)
            : $this->htmlResponse($status, $message);

        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * @param array<string, string> $fields
     */
    private function jsonResponse(int $status, string $code, string $message, array $fields, Throwable $e): Response
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== []) {
            $error['fields'] = $fields;
        }
        if ($this->debug && $status === 500) {
            $error['debug'] = ['exception' => $e::class, 'message' => $e->getMessage()];
        }

        return Response::json(['error' => $error], $status);
    }

    private function htmlResponse(int $status, string $message): Response
    {
        try {
            $html = $this->view->render('error', [
                'title' => $status === 404 ? 'Page not found' : 'Error',
                'status' => $status,
                'message' => $message,
                'user' => null,
                'csrfToken' => null,
            ]);
        } catch (Throwable $viewError) {
            $this->log($viewError);
            $html = '<!DOCTYPE html><title>Error</title><p>' . e($message) . '</p>';
        }

        return Response::html($html, $status);
    }

    private function log(Throwable $e): void
    {
        $line = sprintf('[%s] %s: %s in %s:%d', date('c'), $e::class, $e->getMessage(), $e->getFile(), $e->getLine());

        if ($this->logger !== null) {
            ($this->logger)($line);

            return;
        }

        error_log($line . "\n" . $e->getTraceAsString());
    }
}
