<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;

/**
 * Shape of massage requests. Whether the healing is allowed and what it costs is decided by MassageService.
 */
final readonly class MassageValidator
{
    /**
     * `{"gladiatorId": id, "health": amount}`.
     *
     * @param array<string, mixed> $input
     * @return array{gladiatorId: int, health: int}
     */
    public function treatment(array $input): array
    {
        $errors = [];
        $id = $input['gladiatorId'] ?? null;
        if (!is_int($id) || $id < 1) {
            $errors['gladiatorId'] = 'Choose a gladiator.';
        }
        $health = $input['health'] ?? null;
        if (!is_int($health) || $health < 1) {
            $errors['health'] = 'Choose how much health to restore.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return ['gladiatorId' => $id, 'health' => $health];
    }
}
