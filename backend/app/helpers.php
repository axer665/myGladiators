<?php

declare(strict_types=1);

if (!function_exists('e')) {
    /**
     * Escapes a value for safe output in HTML text and attribute contexts.
     */
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
