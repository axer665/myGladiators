<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Migrator;
use Tests\Support\DatabaseTestCase;

final class MigratorTest extends DatabaseTestCase
{
    public function testAllMigrationsAreRecordedAndRerunIsANoOp(): void
    {
        $directory = $this->config['paths']['migrations'];
        $files = array_map('basename', glob($directory . '/*.sql') ?: []);
        sort($files);

        $applied = array_column($this->db->fetchAll('SELECT filename FROM schema_migrations ORDER BY filename'), 'filename');

        self::assertSame($files, $applied);
        self::assertSame([], (new Migrator($this->db, $directory))->migrate());
    }
}
