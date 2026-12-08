<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Exceptions\ValidationException;
use App\Repositories\BuildingRepository;
use App\Repositories\GladiatorRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\UserRepository;
use App\Services\Auth\RegistrationService;
use App\Services\School\SchoolService;
use App\Validators\RegistrationValidator;
use Tests\Support\DatabaseTestCase;

final class RegistrationServiceTest extends DatabaseTestCase
{
    private function service(): RegistrationService
    {
        $schoolService = new SchoolService(
            $this->db,
            new SchoolRepository($this->db),
            new BuildingRepository($this->db),
            new LedgerRepository($this->db),
            new GladiatorRepository($this->db),
            500,
        );

        return new RegistrationService(
            $this->db,
            new UserRepository($this->db),
            $schoolService,
            new RegistrationValidator(),
        );
    }

    /**
     * @return array<string, string>
     */
    private static function input(): array
    {
        return [
            'username' => 'Crixus',
            'email' => 'crixus@example.com',
            'password' => 'gaul strength',
            'password_confirmation' => 'gaul strength',
        ];
    }

    public function testCreatesUserAndFoundsSchool(): void
    {
        $user = $this->service()->register(self::input());

        $school = (new SchoolRepository($this->db))->findByUserId($user->id);
        self::assertSame('Crixus', $user->username);
        self::assertNotNull($school);
        self::assertSame(500, $school->balance);
        self::assertSame(
            ['barracks' => 1, 'forge' => 1, 'healer' => 1, 'massage_room' => 1, 'slave_trader' => 1],
            self::sorted((new BuildingRepository($this->db))->levels($school->id)),
        );

        $ledger = (new LedgerRepository($this->db))->entries($school->id);
        self::assertCount(1, $ledger);
        self::assertSame('starting_grant', $ledger[0]['kind']);
        self::assertSame(500, (int) $ledger[0]['amount']);
    }

    public function testDuplicateIsAValidationError(): void
    {
        $this->service()->register(self::input());

        $this->expectException(ValidationException::class);
        $this->service()->register(self::input());
    }

    /**
     * @param array<string, int> $levels
     * @return array<string, int>
     */
    private static function sorted(array $levels): array
    {
        ksort($levels);

        return $levels;
    }
}
