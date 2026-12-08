<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Domain\School\BuildingType;
use App\Models\User;
use App\Services\School\SchoolService;

final class SchoolController
{
    public function __construct(
        private readonly SchoolService $schools,
        private readonly string $currency,
    ) {
    }

    /**
     * The current user's school. Always scoped to the session user; there is
     * no way to request another player's school.
     */
    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->attribute('user');
        $overview = $this->schools->overview($user->id);

        $buildings = [];
        foreach (BuildingType::cases() as $type) {
            $buildings[] = [
                'type' => $type->value,
                'name' => $type->label(),
                'level' => $overview->buildingLevels[$type->value] ?? null,
            ];
        }

        return Response::json(['data' => [
            'id' => $overview->school->id,
            'owner' => $user->toPublicArray(),
            'createdAt' => $overview->school->createdAt->format(DATE_ATOM),
            'balance' => $overview->school->balance,
            'currency' => $this->currency,
            'buildings' => $buildings,
            'barracks' => ['capacity' => $overview->barracksCapacity, 'occupied' => $overview->gladiatorCount],
        ]]);
    }
}
