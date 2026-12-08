<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Applies plain SQL migration files in filename order, each in its own transaction.
 * Applied files are recorded in the schema_migrations table.
 */
final class Migrator
{
    /** Arbitrary constant key so that concurrent migrators wait for each other. */
    private const int ADVISORY_LOCK_KEY = 7_270_001;

    public function __construct(
        private readonly Database $db,
        private readonly string $directory,
    ) {
    }

    /**
     * @return list<string> filenames applied by this run
     */
    public function migrate(): array
    {
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                filename TEXT PRIMARY KEY,
                applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
            )'
        );

        $this->db->fetchValue('SELECT pg_advisory_lock(?)', [self::ADVISORY_LOCK_KEY]);

        try {
            return $this->applyPending();
        } finally {
            $this->db->fetchValue('SELECT pg_advisory_unlock(?)', [self::ADVISORY_LOCK_KEY]);
        }
    }

    /**
     * @return list<string>
     */
    private function applyPending(): array
    {
        $applied = array_column(
            $this->db->fetchAll('SELECT filename FROM schema_migrations'),
            'filename',
        );
        $applied = array_flip($applied);

        $files = glob($this->directory . '/*.sql');
        if ($files === false) {
            throw new RuntimeException('Cannot read migrations directory.');
        }
        sort($files, SORT_STRING);

        $ran = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (isset($applied[$name])) {
                continue;
            }

            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException("Cannot read migration {$name}.");
            }

            $this->db->transaction(function (Database $db) use ($sql, $name): void {
                $db->pdo()->exec($sql);
                $db->execute('INSERT INTO schema_migrations (filename) VALUES (?)', [$name]);
            });

            $ran[] = $name;
        }

        return $ran;
    }
}
