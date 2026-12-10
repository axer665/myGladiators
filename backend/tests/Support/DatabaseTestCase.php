<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need the test database. Every test starts with empty tables.
 */
abstract class DatabaseTestCase extends TestCase
{
    /** Tables emptied before each test. Add new tables here as migrations are added. */
    private const array TABLES = ['equipment_sets', 'gladiator_injuries', 'tournament_rewards', 'tournament_selections', 'tournament_matches', 'tournament_roster', 'tournament_registrations', 'tournaments', 'tournament_cycles', 'battle_participants', 'battles', 'arena_entries', 'arena_requests', 'trader_offers', 'gladiators', 'school_ledger', 'school_buildings', 'schools', 'users'];

    protected Database $db;

    /** @var array<string, mixed> */
    protected array $config;

    protected function setUp(): void
    {
        parent::setUp();

        if (!TEST_DATABASE_AVAILABLE) {
            self::markTestSkipped('Test database is not available.');
        }

        $this->config = require dirname(__DIR__, 2) . '/config/app.php';
        $this->db = new Database($this->config['database']);
        $this->db->execute('TRUNCATE ' . implode(', ', self::TABLES) . ' RESTART IDENTITY CASCADE');
    }
}
