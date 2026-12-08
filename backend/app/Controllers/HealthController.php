<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use Throwable;

final class HealthController
{
    public function __construct(private readonly Database $db)
    {
    }

    public function show(Request $request): Response
    {
        try {
            $this->db->fetchValue('SELECT 1');
            $database = 'ok';
        } catch (Throwable $e) {
            error_log('Health check: database unavailable: ' . $e->getMessage());
            $database = 'unavailable';
        }

        $ok = $database === 'ok';

        return Response::json(
            ['status' => $ok ? 'ok' : 'degraded', 'database' => $database],
            $ok ? 200 : 503,
        );
    }
}
