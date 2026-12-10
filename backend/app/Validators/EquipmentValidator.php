<?php

declare(strict_types=1);

namespace App\Validators;

use App\Core\Exceptions\ValidationException;

/**
 * Shape of equipment requests. Ownership, location and class are checked by EquipmentService.
 */
final readonly class EquipmentValidator
{
    /**
     * `{"setId": id}`.
     *
     * @param array<string, mixed> $input
     */
    public function setId(array $input): int
    {
        $id = $input['setId'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new ValidationException(['setId' => 'Choose an equipment set.']);
        }

        return $id;
    }
}
