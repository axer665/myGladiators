<?php

declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;
use Throwable;

/**
 * Renders plain PHP templates from app/Views.
 * Templates must escape every dynamic value with e().
 */
final class View
{
    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Renders $template, then wraps it in $layout (pass null for a full-page template).
     *
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $content = $this->renderFile($template, $data);

        if ($layout === null) {
            return $content;
        }

        return $this->renderFile($layout, ['content' => $content] + $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $template, array $data): string
    {
        if (preg_match('#^[a-z0-9_-]+(/[a-z0-9_-]+)*$#', $template) !== 1) {
            throw new InvalidArgumentException("Invalid template name: {$template}");
        }

        $path = $this->directory . '/' . $template . '.php';
        if (!is_file($path)) {
            throw new InvalidArgumentException("Template not found: {$template}");
        }

        $render = static function (string $__path, array $__data): void {
            extract($__data, EXTR_SKIP);
            require $__path;
        };

        ob_start();
        try {
            $render($path, $data);
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        return (string) ob_get_clean();
    }
}
